<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Captcha;

/**
 * Решение капчи (сервис или расширение).
 */
interface CaptchaSolverInterface {

	/**
	 * Поддерживает ли тип капчи.
	 */
	public function supports(string $type): bool;

	/**
	 * Возвращает токен решения.
	 *
	 * @throws \RuntimeException Нет ключа / сбой сервиса.
	 */
	public function solve(CaptchaChallenge $challenge, array $config): string;

}
