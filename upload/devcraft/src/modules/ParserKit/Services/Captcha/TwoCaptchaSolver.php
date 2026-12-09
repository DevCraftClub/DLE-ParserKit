<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Captcha;

use RuntimeException;
use TwoCaptcha\TwoCaptcha;

/**
 * Базовые типы через пакет 2captcha/2captcha: reCAPTCHA v2 и Turnstile.
 */
final class TwoCaptchaSolver implements CaptchaSolverInterface {

	public function supports(string $type): bool {
		return in_array($type, ['recaptcha_v2', 'turnstile'], TRUE);
	}

	public function solve(CaptchaChallenge $challenge, array $config): string {
		$key = trim((string) ($config['captcha_2captcha_key'] ?? ''));

		if ($key === '') {
			throw new RuntimeException('Не задан ключ 2captcha в настройках ParserKit');
		}

		if (!class_exists(TwoCaptcha::class)) {
			throw new RuntimeException('Пакет 2captcha/2captcha не установлен');
		}

		$solver = new TwoCaptcha($key);

		try {
			$result = match ($challenge->type) {
				'recaptcha_v2' => $solver->recaptcha([
					'sitekey' => $challenge->sitekey,
					'url'     => $challenge->pageUrl,
				]),
				'turnstile' => $solver->turnstile([
					'sitekey' => $challenge->sitekey,
					'url'     => $challenge->pageUrl,
				]),
				default => throw new RuntimeException('Тип капчи не поддерживается в ядре: ' . $challenge->type),
			};
		} catch (\Throwable $e) {
			throw new RuntimeException('2captcha: ' . $e->getMessage(), 0, $e);
		}

		$token = trim((string) ($result->code ?? ''));

		if ($token === '') {
			throw new RuntimeException('2captcha вернул пустой токен');
		}

		return $token;
	}

}
