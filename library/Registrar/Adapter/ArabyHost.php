<?php

declare(strict_types=1);

require_once __DIR__ . '/ArabyHost/Problem.php';
require_once __DIR__ . '/ArabyHost/Api.php';

/**
 * ArabyHost domain registrar for FOSSBilling.
 *
 * Sells domain names to your clients through your ArabyHost reseller account: each name is paid for from a prepaid
 * balance in Egyptian pounds or US dollars.
 *
 * @see https://arabyhost.com/en/domain-reseller/
 *
 * @license MIT
 */
class Registrar_Adapter_ArabyHost extends Registrar_AdapterAbstract
{
    private readonly string $key;

    private readonly bool $alwaysPrivate;

    private readonly bool $accountPointing;

    /** @param array<string, mixed> $options */
    public function __construct($options)
    {
        $this->key = trim((string) ($options['api-key'] ?? ''));
        if ($this->key === '') {
            throw new Registrar_Exception('The ":domain_registrar" domain registrar is not fully configured. Please configure the :missing', [':domain_registrar' => 'ArabyHost', ':missing' => 'API key'], 3001);
        }
        $this->alwaysPrivate = (string) ($options['always-private'] ?? '1') !== '0';
        $this->accountPointing = (string) ($options['account-pointing'] ?? '0') === '1';
    }

    public static function getConfig(): array
    {
        return [
            'label' => 'Sells domain names through your ArabyHost reseller account. Each name is paid for from your prepaid balance.',
            'form' => [
                'api-key' => ['password', [
                    'label' => 'API key',
                    'description' => 'From your ArabyHost panel: Domain reseller, then API keys. If the key is limited to certain addresses, add the address of this server.',
                    'required' => true,
                    'secret' => true,
                ]],
                'always-private' => ['radio', [
                    'label' => 'WHOIS privacy on every new name',
                    'description' => 'It costs you nothing. Your client can turn it off later.',
                    'multiOptions' => ['1' => 'Yes', '0' => 'No'],
                    'default' => '1',
                    'required' => false,
                ]],
                'account-pointing' => ['radio', [
                    'label' => 'Where new names point',
                    'description' => 'Your ArabyHost account can hold default nameservers or DNS records for new names.',
                    'multiOptions' => ['0' => 'The nameservers of the FOSSBilling order', '1' => 'The default of my ArabyHost account'],
                    'default' => '0',
                    'required' => false,
                ]],
            ],
        ];
    }

    // ---------------------------------------------------------------- search

    public function isDomainAvailable(Registrar_Domain $domain): bool
    {
        return $this->check($domain)['available'] === true;
    }

    public function isDomaincanBeTransferred(Registrar_Domain $domain): bool
    {
        // Held by someone, and not already through ArabyHost.
        return $this->check($domain)['reason'] === 'not_available';
    }

    // ---------------------------------------------------------------- purchases

    public function registerDomain(Registrar_Domain $domain): bool
    {
        return $this->purchase(function (Registrar_Adapter_ArabyHost_Api $api) use ($domain): void {
            $name = $this->name($domain);
            $api->buy('/domains', [
                'domain' => $name,
                'years' => max(1, (int) $domain->getRegistrationPeriod()),
                'contact' => $this->owner($domain),
                'privacy' => $this->alwaysPrivate || $domain->getPrivacyEnabled() === true,
            ] + $this->pointing($domain), 'register|' . $name . '|' . $this->orderId(), fn (array $placed): bool => in_array($placed['domain']['status'] ?? '', ['active', 'registering'], true));
        });
    }

    public function transferDomain(Registrar_Domain $domain): bool
    {
        return $this->purchase(function (Registrar_Adapter_ArabyHost_Api $api) use ($domain): void {
            $code = trim((string) $domain->getEpp());
            if ($code === '') {
                throw new Registrar_Adapter_ArabyHost_Problem('auth_code', 'Enter the transfer (EPP) code the client got from the current registrar.');
            }
            $name = $this->name($domain);
            $api->buy('/domains/transfer', ['domain' => $name, 'auth_code' => $code, 'contact' => $this->owner($domain)] + $this->pointing($domain),
                'transfer|' . $name . '|' . $this->orderId() . '|' . $code, fn (array $placed): bool => in_array($placed['domain']['status'] ?? '', ['active', 'transfer_pending'], true));
        });
    }

    public function renewDomain(Registrar_Domain $domain): bool
    {
        return $this->purchase(function (Registrar_Adapter_ArabyHost_Api $api) use ($domain): void {
            $path = $this->path($domain);
            $years = max(1, (int) $domain->getRegistrationPeriod());
            // The order's own date moves only when a renewal worked, so an order renewed again after a lost answer keeps its id.
            $known = $this->orderExpiry() ?? $this->day($domain->getExpirationTime()) ?? (string) $api->get($path)['expires_at'];
            $api->buy($path . '/renew', ['years' => $years], 'renew|' . $this->name($domain) . '|' . $known . '|' . $years, function (array $placed) use ($known, $years): bool {
                // Done when the registry's date is already these years past the one the order holds.
                $reached = strtotime((string) ($placed['domain']['expires_at'] ?? ''));
                $wanted = strtotime($known . ' +' . $years . ' years -5 days');

                return $reached !== false && $wanted !== false && $reached >= $wanted;
            });
        });
    }

    // ---------------------------------------------------------------- a name's settings

    public function getDomainDetails(Registrar_Domain $domain): Registrar_Domain
    {
        return $this->ask(function (Registrar_Adapter_ArabyHost_Api $api) use ($domain): Registrar_Domain {
            $now = $api->get($this->path($domain));
            if ($now['status'] === 'gone') {
                throw new Registrar_Adapter_ArabyHost_Problem('gone', 'This name is no longer in your ArabyHost account: its transfer did not arrive, it moved to another registrar, or it was not renewed in time.');
            }
            if ($now['expires_at'] !== null) {
                $domain->setExpirationTime(strtotime($now['expires_at'] . ' 00:00:00 UTC'));
            }
            if (is_bool($now['locked'] ?? null)) {
                $domain->setLocked($now['locked']);
            }
            if (is_bool($now['privacy'] ?? null)) {
                $domain->setPrivacyEnabled($now['privacy']);
            }
            $nameservers = array_values((array) ($now['nameservers'] ?? []));
            if ($nameservers !== []) {
                $domain->setNs1($nameservers[0] ?? null)->setNs2($nameservers[1] ?? null)->setNs3($nameservers[2] ?? null)->setNs4($nameservers[3] ?? null);
            }

            return $domain;
        });
    }

    public function modifyNs(Registrar_Domain $domain): bool
    {
        return $this->ask(function (Registrar_Adapter_ArabyHost_Api $api) use ($domain): bool {
            $nameservers = $this->nameservers($domain);
            if (count($nameservers) < 2) {
                throw new Registrar_Adapter_ArabyHost_Problem('nameservers', 'Enter at least two nameservers.');
            }
            $api->put($this->path($domain) . '/nameservers', ['nameservers' => $nameservers]);

            return true;
        });
    }

    public function modifyContact(Registrar_Domain $domain): bool
    {
        return $this->ask(function (Registrar_Adapter_ArabyHost_Api $api) use ($domain): bool {
            $api->put($this->path($domain) . '/contact', ['contact' => $this->owner($domain)]);

            return true;
        });
    }

    public function getEpp(Registrar_Domain $domain): string
    {
        // Asking for the code unlocks the name: a transfer cannot start while it is locked.
        return $this->ask(fn (Registrar_Adapter_ArabyHost_Api $api): string => (string) $api->get($this->path($domain) . '/auth-code', 45)['auth_code']);
    }

    public function lock(Registrar_Domain $domain): bool
    {
        return $this->ask(function (Registrar_Adapter_ArabyHost_Api $api) use ($domain): bool {
            $api->post($this->path($domain) . '/lock', [], 45);

            return true;
        });
    }

    public function unlock(Registrar_Domain $domain): bool
    {
        // The API unlocks a name by giving its transfer code, which the client asks for separately.
        $this->getEpp($domain);

        return true;
    }

    public function enablePrivacyProtection(Registrar_Domain $domain): bool
    {
        return $this->privacy($domain, true);
    }

    public function disablePrivacyProtection(Registrar_Domain $domain): bool
    {
        return $this->privacy($domain, false);
    }

    public function deleteDomain(Registrar_Domain $domain): never
    {
        throw new Registrar_Exception(':type: does not support :action:', [':type:' => 'ArabyHost', ':action:' => __trans('deleting domains')]);
    }

    // ---------------------------------------------------------------- helpers

    /** Runs something a client may have asked for: what concerns the reseller's account stays in the log. */
    private function ask(callable $work): mixed
    {
        try {
            return $work($this->api());
        } catch (Registrar_Adapter_ArabyHost_Problem $e) {
            throw new Registrar_Exception($e->isAboutTheAccount() ? 'The registrar cannot be reached right now. Please try again later or contact support.' : $e->explain());
        }
    }

    /** Runs a purchase, whose error is kept on the order for the staff to read. */
    private function purchase(callable $work): bool
    {
        if ($this->_testMode) {
            throw new Registrar_Exception('ArabyHost has no test registry: a purchase here is a real one. Turn test mode off to buy names.');
        }

        try {
            $work($this->api());
        } catch (Registrar_Adapter_ArabyHost_Problem $e) {
            throw new Registrar_Exception($e->explain());
        }

        return true;
    }

    private function api(): Registrar_Adapter_ArabyHost_Api
    {
        return new Registrar_Adapter_ArabyHost_Api($this->getHttpClient(), $this->getLog(), $this->key);
    }

    /** @return array{available: bool|null, reason: string|null} */
    private function check(Registrar_Domain $domain): array
    {
        return $this->ask(function (Registrar_Adapter_ArabyHost_Api $api) use ($domain): array {
            $row = $api->post('/domains/check', ['domains' => [$this->name($domain)]], 45)[0] ?? [];
            if (!is_bool($row['available'] ?? null)) {
                throw new Registrar_Adapter_ArabyHost_Problem('try_again', 'The registry did not answer about this name. Please try again in a minute.');
            }

            return ['available' => $row['available'] && ($row['reason'] ?? null) === null, 'reason' => $row['reason'] ?? null];
        });
    }

    private function privacy(Registrar_Domain $domain, bool $on): bool
    {
        return $this->ask(function (Registrar_Adapter_ArabyHost_Api $api) use ($domain, $on): bool {
            $api->put($this->path($domain) . '/privacy', ['enabled' => $on]);

            return true;
        });
    }

    private function name(Registrar_Domain $domain): string
    {
        $name = mb_strtolower($domain->getSld() . '.' . ltrim((string) $domain->getTld(), '.'));
        if (preg_match('/[^\x20-\x7e]/', $name) === 1 && function_exists('idn_to_ascii')) {
            return idn_to_ascii($name) ?: $name;
        }

        return $name;
    }

    private function path(Registrar_Domain $domain): string
    {
        return '/domains/' . rawurlencode($this->name($domain));
    }

    /** @return string[] */
    private function nameservers(Registrar_Domain $domain): array
    {
        $list = array_map(fn ($one): string => strtolower(rtrim(trim((string) $one), '.')), [$domain->getNs1(), $domain->getNs2(), $domain->getNs3(), $domain->getNs4()]);

        return array_values(array_unique(array_filter($list, fn (string $one): bool => $one !== '')));
    }

    /** @return array{nameservers?: string[]} nothing when the account's own default should be used */
    private function pointing(Registrar_Domain $domain): array
    {
        $nameservers = $this->nameservers($domain);

        return $this->accountPointing || count($nameservers) < 2 ? [] : ['nameservers' => $nameservers];
    }

    /** @return array<string, string> */
    private function owner(Registrar_Domain $domain): array
    {
        $c = $domain->getContactRegistrar();
        if (!$c instanceof Registrar_Domain_Contact) {
            throw new Registrar_Adapter_ArabyHost_Problem('contact', 'The name has no owner details.');
        }
        $cc = preg_replace('/\D+/', '', (string) $c->getTelCc());

        return [
            'name' => trim($c->getFirstName() . ' ' . $c->getLastName()),
            'email' => trim((string) $c->getEmail()),
            'phone_cc' => $cc === '' ? '' : '+' . $cc,
            'phone' => (string) preg_replace('/\D+/', '', (string) $c->getTel()),
            'address' => trim($c->getAddress1() . ' ' . $c->getAddress2()),
            'city' => trim((string) $c->getCity()),
            'zip' => trim((string) $c->getZip()),
            'country' => strtoupper(trim((string) $c->getCountry())),
        ];
    }

    private function orderId(): string
    {
        return $this->_order !== null && method_exists($this->_order, 'getId') ? (string) $this->_order->getId() : '0';
    }

    private function orderExpiry(): ?string
    {
        return $this->_order !== null && method_exists($this->_order, 'getExpiresAt') ? $this->day($this->_order->getExpiresAt()) : null;
    }

    /** A date as FOSSBilling may hold it (a timestamp or a date object), as the day it is in UTC. */
    private function day(mixed $date): ?string
    {
        if ($date instanceof DateTimeInterface) {
            $date = $date->getTimestamp();
        }

        return is_numeric($date) && (int) $date > 0 ? gmdate('Y-m-d', (int) $date) : null;
    }
}
