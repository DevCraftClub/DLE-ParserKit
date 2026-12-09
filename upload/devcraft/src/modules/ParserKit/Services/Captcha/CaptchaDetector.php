<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Captcha;

/**
 * Ищет reCAPTCHA v2 / Turnstile в HTML ответа.
 */
final class CaptchaDetector {

	public function detect(string $html, string $pageUrl): ?CaptchaChallenge {
		if ($html === '') {
			return NULL;
		}

		if (preg_match('/data-sitekey=["\']([^"\']+)["\'].*?cf-turnstile|cf-turnstile[^>]*data-sitekey=["\']([^"\']+)["\']/is', $html, $m) === 1) {
			$key = $m[1] !== '' ? $m[1] : ($m[2] ?? '');

			if ($key !== '') {
				return new CaptchaChallenge('turnstile', $key, $pageUrl);
			}
		}

		if (preg_match('/class=["\'][^"\']*g-recaptcha[^"\']*["\'][^>]*data-sitekey=["\']([^"\']+)["\']/i', $html, $m) === 1
			|| preg_match('/data-sitekey=["\']([^"\']+)["\'][^>]*class=["\'][^"\']*g-recaptcha/i', $html, $m) === 1
			|| preg_match('/grecaptcha\.render\([^)]*["\']sitekey["\']\s*:\s*["\']([^"\']+)["\']/i', $html, $m) === 1
		) {
			return new CaptchaChallenge('recaptcha_v2', $m[1], $pageUrl);
		}

		return NULL;
	}

}
