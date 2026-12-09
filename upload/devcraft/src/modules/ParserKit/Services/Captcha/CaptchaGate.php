<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Captcha;

use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use RuntimeException;

/**
 * Пауза антиспама + решение капчи или ошибка для окна в UI.
 */
final class CaptchaGate {

	public function __construct(
		private readonly CaptchaDetector       $detector = new CaptchaDetector(),
		private readonly CaptchaSolverRegistry $registry = new CaptchaSolverRegistry(),
	) {}

	/**
	 * Если в теле капча — ждёт таймаут и пытается решить.
	 *
	 * @return ?string Токен или null, если капчи нет.
	 *
	 * @throws RuntimeException Сбой / нет ключа (UI покажет окно).
	 */
	public function resolveIfPresent(string $html, string $pageUrl, array $options = []): ?string {
		$manual = trim((string) ($options['captcha_token'] ?? ''));

		if ($manual !== '') {
			return $manual;
		}

		$challenge = $this->detector->detect($html, $pageUrl);

		if ($challenge === NULL) {
			return NULL;
		}

		$config = DataManager::getConfig(ParserKitIdentity::code());
		$config = is_array($config) ? $config : [];
		$wait   = max(0, min(120, (int) ($config['captcha_antispam_sec'] ?? 5)));

		if ($wait > 0) {
			usleep($wait * 1_000_000);
		}

		// DevCraft ParserKitExtended: start
		// якорь: альтернативный путь решения до TwoCaptchaSolver
		// DevCraft ParserKitExtended: end

		try {
			return $this->registry->solve($challenge, $config);
		} catch (RuntimeException $e) {
			throw new RuntimeException(
				'CAPTCHA_MANUAL:' . $challenge->type . ':' . $challenge->sitekey . '|' . $e->getMessage(),
				0,
				$e,
			);
		}
	}

}
