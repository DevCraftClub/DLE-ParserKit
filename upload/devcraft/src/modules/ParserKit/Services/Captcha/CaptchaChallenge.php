<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Captcha;

/**
 * Обнаруженная капча на странице ответа.
 */
final class CaptchaChallenge {

	public function __construct(
		public readonly string $type,
		public readonly string $sitekey,
		public readonly string $pageUrl,
	) {}

}
