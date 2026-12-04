<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use RuntimeException;

/**
 * Шифрование секретов донора в БД (libsodium secretbox).
 *
 * Ключ выводится из SECURE_AUTH_KEY DLE. Старые открытые значения
 * читаются как есть и шифруются при следующем сохранении.
 *
 * @package    DevCraft\Modules\ParserKit
 * @since      210.1.1
 * @subpackage Services
 */
final class SecretBox {

	private const string PREFIX = 'pk1:';

	/**
	 * Шифрует строку. Пустая и уже зашифрованная не меняются.
	 *
	 * @param   string  $plain  Строковое значение.
	 *
	 * @return string Строковый результат.
	 */
	public static function seal(string $plain): string {
		if ($plain === '' || str_starts_with($plain, self::PREFIX)) {
			return $plain;
		}

		$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
		$cipher = sodium_crypto_secretbox($plain, $nonce, self::key());

		return self::PREFIX . sodium_bin2base64(
			$nonce . $cipher,
			SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
		);
	}

	/**
	 * Расшифровывает строку. Без префикса — наследие в открытом виде.
	 *
	 * @param   string  $stored  Строковое значение.
	 *
	 * @return string Строковый результат.
	 */
	public static function open(string $stored): string {
		if (!str_starts_with($stored, self::PREFIX)) {
			return $stored;
		}

		try {
			$raw = sodium_base642bin(
				substr($stored, strlen(self::PREFIX)),
				SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
			);
			$nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
			$plain = sodium_crypto_secretbox_open(
				substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
				$nonce,
				self::key(),
			);
		} catch (\SodiumException|\Throwable) {
			throw new RuntimeException(__('Секрет донора не расшифровывается'));
		}

		if ($plain === false) {
			throw new RuntimeException(__('Секрет донора не расшифровывается'));
		}

		return $plain;
	}

	/**
	 * Выводит ключ SecretBox из SECURE_AUTH_KEY.
	 *
	 * @return string
	 */
	private static function key(): string {
		if (!defined('SECURE_AUTH_KEY') || (string) SECURE_AUTH_KEY === '') {
			throw new RuntimeException(__('Нет SECURE_AUTH_KEY для шифрования секретов ParserKit'));
		}

		/** @var non-empty-string $derived */
		$derived = sodium_crypto_kdf_derive_from_key(
			SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
			1,
			'pkdonor1',
			hash('sha256', (string) SECURE_AUTH_KEY, true),
		);

		return $derived;
	}

}
