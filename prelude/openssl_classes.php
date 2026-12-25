<?php

/**
 * PHP 8.6 `Openssl\` classes. A Session is its PEM text: every accessor hands it back to libssl
 * (__mc_ossl_sess_* in src/Runtime/Stdlib/Openssl.php), so no SSL_SESSION* is held and nothing needs a destructor.
 * The TLS stream options that would produce or consume one are not implemented yet.
 */
namespace Openssl {
    class OpensslException extends \Exception {}

    final class Psk
    {
        public const int MAX_PSK_LEN = 256;
        public const int MAX_IDENTITY_LEN = 128;

        public protected(set) readonly string $psk;
        public protected(set) readonly ?string $identity;

        public function __construct(string $psk, ?string $identity = null)
        {
            if ($psk === '') {
                throw new \ValueError('Openssl\\Psk::__construct(): Argument #1 ($psk) must not be empty');
            }
            if (\strlen($psk) > 256) {
                throw new \ValueError('Openssl\\Psk::__construct(): Argument #1 ($psk) must not exceed 256 bytes');
            }
            if ($identity !== null && \strlen($identity) > 128) {
                throw new \ValueError('Openssl\\Psk::__construct(): Argument #2 ($identity) must not exceed 128 bytes');
            }
            $this->psk = $psk;
            $this->identity = $identity;
        }
    }

    final class Session
    {
        public protected(set) readonly string $id;

        private string $pem = '';
        private static bool $building = false;

        public function __construct()
        {
            if (!self::$building) {
                throw new \Error('Cannot directly construct Openssl\\Session, use Openssl\\Session::import() or TLS session callbacks');
            }
        }

        public static function import(string $data, int $format = 2): Session
        {
            if ($format !== 0 && $format !== 2) {
                throw new \ValueError('Openssl\\Session::import(): Argument #2 ($format) must be OPENSSL_ENCODING_DER or OPENSSL_ENCODING_PEM');
            }
            $pem = \__mc_ossl_sess_convert($data, $format === 0, false);
            if ($pem === '') { throw new OpensslException('Failed to import session data'); }
            self::$building = true;
            $s = new Session();
            self::$building = false;
            $s->pem = $pem;
            $s->id = (string)\__mc_ossl_sess_info($pem)['id'];

            return $s;
        }

        public function export(int $format = 2): string
        {
            if ($format !== 0 && $format !== 2) {
                throw new \ValueError('Openssl\\Session::export(): Argument #1 ($format) must be OPENSSL_ENCODING_DER or OPENSSL_ENCODING_PEM');
            }

            return $format === 2 ? $this->pem : \__mc_ossl_sess_convert($this->pem, false, true);
        }

        public function isResumable(): bool { return (bool)\__mc_ossl_sess_info($this->pem)['resumable']; }

        public function getTimeout(): int { return (int)\__mc_ossl_sess_info($this->pem)['timeout']; }

        public function getCreatedAt(): int { return (int)\__mc_ossl_sess_info($this->pem)['created']; }

        public function getProtocol(): ?string { return \__mc_ossl_sess_info($this->pem)['protocol']; }

        public function getCipher(): ?string { return \__mc_ossl_sess_info($this->pem)['cipher']; }

        public function hasTicket(): bool { return (bool)\__mc_ossl_sess_info($this->pem)['ticket']; }

        public function getTicketLifetimeHint(): ?int { return \__mc_ossl_sess_info($this->pem)['hint']; }

        /** @return array<string,string> */
        public function __serialize(): array { return ['pem' => $this->pem]; }

        /** @param array<string,mixed> $data */
        public function __unserialize(array $data): void
        {
            if ($this->pem !== '') {
                throw new \Error('Cannot call Openssl\\Session::__unserialize() on an already-initialized session');
            }
            if (!isset($data['pem']) || !\is_string($data['pem'])) {
                throw new OpensslException('Invalid serialization data');
            }
            $pem = \__mc_ossl_sess_convert($data['pem'], false, false);
            if ($pem === '') { throw new OpensslException('Failed to unserialize session'); }
            $this->pem = $pem;
            $this->id = (string)\__mc_ossl_sess_info($pem)['id'];
        }
    }
}
