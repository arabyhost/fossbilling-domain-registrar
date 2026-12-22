<?php

// The few FOSSBilling and Symfony classes the module touches, as small as they can be, so it runs without FOSSBilling.

namespace Symfony\Contracts\HttpClient\Exception {
    interface ExceptionInterface extends \Throwable {}
}

namespace Symfony\Contracts\HttpClient {
    interface HttpClientInterface
    {
        public function request(string $method, string $url, array $options = []);
    }
}

namespace {
    function __trans(string $text): string
    {
        return $text;
    }

    class Registrar_Exception extends Exception
    {
        public function __construct(string $message, array|int|null $variables = null, int $code = 0)
        {
            parent::__construct(is_array($variables) ? strtr($message, $variables) : $message, $code);
        }
    }

    /** An answer of the pretend network. */
    class FakeAnswer
    {
        public function __construct(private int $status, private string $body) {}

        public function getStatusCode(): int
        {
            return $this->status;
        }

        public function getContent(bool $throw = true): string
        {
            return $this->body;
        }
    }

    class FakeNetworkDown extends RuntimeException implements Symfony\Contracts\HttpClient\Exception\ExceptionInterface {}

    abstract class Registrar_AdapterAbstract
    {
        /** @var callable(string, string, ?array<string, mixed>, string): array{0: int, 1: string} */
        public static $network;

        protected $_testMode = false;

        protected $_order = null;

        abstract public static function getConfig();

        abstract public function isDomainAvailable(Registrar_Domain $domain);

        abstract public function isDomaincanBeTransferred(Registrar_Domain $domain);

        abstract public function modifyNs(Registrar_Domain $domain);

        abstract public function modifyContact(Registrar_Domain $domain);

        abstract public function transferDomain(Registrar_Domain $domain);

        abstract public function getDomainDetails(Registrar_Domain $domain);

        abstract public function getEpp(Registrar_Domain $domain);

        abstract public function registerDomain(Registrar_Domain $domain);

        abstract public function renewDomain(Registrar_Domain $domain);

        abstract public function deleteDomain(Registrar_Domain $domain);

        abstract public function enablePrivacyProtection(Registrar_Domain $domain);

        abstract public function disablePrivacyProtection(Registrar_Domain $domain);

        abstract public function lock(Registrar_Domain $domain);

        abstract public function unlock(Registrar_Domain $domain);

        public function enableTestMode()
        {
            $this->_testMode = true;

            return $this;
        }

        public function setOrder(object $order): static
        {
            $this->_order = $order;

            return $this;
        }

        /** @var list<string> */
        public static array $logged = [];

        public function getLog(): Psr\Log\LoggerInterface
        {
            return new class extends Psr\Log\AbstractLogger
            {
                public function log($level, string|Stringable $message, array $context = []): void
                {
                    Registrar_AdapterAbstract::$logged[] = $level.' '.$message;
                }
            };
        }

        public function getHttpClient(): Symfony\Contracts\HttpClient\HttpClientInterface
        {
            return new class implements Symfony\Contracts\HttpClient\HttpClientInterface
            {
                public function request(string $method, string $url, array $options = [])
                {
                    $body = isset($options['json']) ? (array) $options['json'] : null;

                    return new FakeAnswer(...(Registrar_AdapterAbstract::$network)($method, $url, $body, $options['headers']['Authorization']));
                }
            };
        }
    }

    /** What a getter and a setter hold, for both objects below. */
    trait Holds
    {
        private array $held = [];

        public function __call(string $name, array $given): mixed
        {
            $what = strtolower(substr($name, 3));
            if (str_starts_with($name, 'get')) {
                return $this->held[$what] ?? null;
            }
            $this->held[$what] = $given[0];

            return $this;
        }
    }

    class Registrar_Domain
    {
        use Holds;

        public function getName(): string
        {
            return $this->getSld().$this->getTld();
        }
    }

    class Registrar_Domain_Contact
    {
        use Holds;
    }
}
