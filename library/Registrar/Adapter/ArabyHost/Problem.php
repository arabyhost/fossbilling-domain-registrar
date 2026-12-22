<?php

declare(strict_types=1);

/** An error from the ArabyHost API: a stable code to act on, and a sentence for people. */
class Registrar_Adapter_ArabyHost_Problem extends Exception
{
    /** What concerns the reseller's own account with ArabyHost, never a client's business. */
    private const ACCOUNT = ['invalid_key', 'ip_not_allowed', 'partner_paused', 'insufficient_balance', 'daily_limit', 'rate_limited', 'no_answer'];

    /** @param array<string, mixed> $details */
    public function __construct(public readonly string $reason, string $message, public readonly array $details = [])
    {
        parent::__construct($message);
    }

    public function isAboutTheAccount(): bool
    {
        return in_array($this->reason, self::ACCOUNT, true) || str_starts_with($this->reason, 'http_');
    }

    /** The whole sentence, with the figures the API gave beside it. */
    public function explain(): string
    {
        $text = $this->getMessage();
        $d = $this->details;
        if ($this->reason === 'insufficient_balance' && isset($d['price'], $d['balance'])) {
            return $text . sprintf(' Price: %1$s %3$s. Balance: %2$s %3$s.', $d['price'], $d['balance'], $d['currency'] ?? '');
        }
        if ($this->reason === 'ip_not_allowed' && isset($d['ip'])) {
            return $text . ' Address seen: ' . $d['ip'] . '.';
        }
        if ($this->reason === 'invalid_years' && isset($d['min_years'], $d['max_years'])) {
            return $text . sprintf(' Allowed: %d to %d.', $d['min_years'], $d['max_years']);
        }
        if ($this->reason === 'invalid_request' && is_array($d['fields'] ?? null)) {
            foreach ($d['fields'] as $field => $problems) {
                $text .= ' ' . str_replace('contact.', 'owner ', (string) $field) . ': ' . implode(' ', (array) $problems);
            }

            return $text;
        }
        if (is_scalar($d['reason'] ?? null) && (string) $d['reason'] !== '') {
            $text .= ' (' . (is_scalar($d['field'] ?? null) ? $d['field'] . ': ' : '') . $d['reason'] . ')';
        }

        return $text;
    }
}
