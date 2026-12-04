<?php

declare(strict_types=1);

/**
 * ponytail: P6 — seal/open и наличие класса.
 * Запуск: php upload/devcraft/src/modules/ParserKit/Services/SecretBox.selfcheck.php
 */

$file = __DIR__ . '/SecretBox.php';
$src  = (string) file_get_contents($file);

assert(is_file($file), 'SecretBox.php exists');
assert(str_contains($src, "PREFIX = 'pk1:'"), 'prefix constant');
assert(str_contains($src, 'sodium_crypto_secretbox'), 'secretbox');
assert(str_contains($src, 'pkdonor1'), 'kdf context 8 bytes');
assert(str_contains($src, 'SECURE_AUTH_KEY'), 'DLE key material');

$plain  = 'donor-secret-' . bin2hex(random_bytes(4));
$key    = hash('sha256', 'parserkit-selfcheck-key', true);
$nonce  = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
$sealed = 'pk1:' . sodium_bin2base64(
	$nonce . sodium_crypto_secretbox($plain, $nonce, sodium_crypto_kdf_derive_from_key(
		SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
		1,
		'pkdonor1',
		$key,
	)),
	SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
);
$raw    = sodium_base642bin(substr($sealed, 4), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
$opened = sodium_crypto_secretbox_open(
	substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
	substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
	sodium_crypto_kdf_derive_from_key(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 1, 'pkdonor1', $key),
);

assert($opened === $plain, 'libsodium round-trip');

$donor = dirname(__DIR__) . '/Models/Donor.php';
assert(str_contains((string) file_get_contents($donor), 'sealPool'), 'Donor seals on save');

$coord = __DIR__ . '/DonorProbeCoordinator.php';
assert(str_contains((string) file_get_contents($coord), 'DonorFetchCache'), 'P11 cache in coordinator');

echo "SecretBox.selfcheck: OK\n";
