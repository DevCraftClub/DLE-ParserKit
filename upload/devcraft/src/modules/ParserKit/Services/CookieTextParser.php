<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use InvalidArgumentException;

/**
 * Разбор вставленного текста cookie (Netscape / Cookie-строка) в пары имя→значение.
 */
final class CookieTextParser {

	/**
	 * Разбирает сырой текст в список cookie-like пар.
	 *
	 * @return list<array{name:string,value:string}>
	 *
	 * @throws InvalidArgumentException Пустой или нераспознанный текст.
	 */
	public function parse(string $raw): array {
		$text = trim(str_replace("\r\n", "\n", $raw));

		if ($text === '') {
			throw new InvalidArgumentException('Вставьте текст cookie для разбора');
		}

		if ($this->looksLikeNetscape($text)) {
			$pairs = $this->parseNetscape($text);
		} else {
			$pairs = $this->parseHeaderLine($text);
		}

		if ($pairs === []) {
			throw new InvalidArgumentException('Не удалось разобрать cookie: нет ни одной пары имя→значение');
		}

		return $pairs;
	}

	private function looksLikeNetscape(string $text): bool {
		if (str_contains($text, '# Netscape') || str_contains($text, '#HttpOnly_')) {
			return TRUE;
		}

		foreach (explode("\n", $text) as $line) {
			$line = trim($line);

			if ($line === '' || str_starts_with($line, '#')) {
				continue;
			}

			$parts = preg_split("/\t+/", $line);

			if (is_array($parts) && count($parts) >= 7) {
				return TRUE;
			}
		}

		return FALSE;
	}

	/**
	 * @return list<array{name:string,value:string}>
	 */
	private function parseNetscape(string $text): array {
		$byName = [];

		foreach (explode("\n", $text) as $line) {
			$line = trim($line);

			if ($line === '' || (str_starts_with($line, '#') && !str_starts_with($line, '#HttpOnly_'))) {
				continue;
			}

			if (str_starts_with($line, '#HttpOnly_')) {
				$line = substr($line, strlen('#HttpOnly_'));
			}

			$parts = preg_split("/\t+/", $line);

			if (!is_array($parts) || count($parts) < 7) {
				continue;
			}

			$name = trim((string) $parts[5]);
			$value = (string) $parts[6];

			if ($name === '') {
				continue;
			}

			$byName[$name] = [
				'name'  => $name,
				'value' => $value,
			];
		}

		return array_values($byName);
	}

	/**
	 * Cookie-заголовок: name=value; name=value
	 *
	 * @return list<array{name:string,value:string}>
	 */
	private function parseHeaderLine(string $text): array {
		$flat = preg_replace("/\s*\n\s*/", '; ', $text) ?? $text;
		$byName = [];

		foreach (explode(';', $flat) as $chunk) {
			$chunk = trim($chunk);

			if ($chunk === '' || !str_contains($chunk, '=')) {
				continue;
			}

			[$name, $value] = array_pad(explode('=', $chunk, 2), 2, '');
			$name = trim($name);

			if ($name === '' || strcasecmp($name, 'HttpOnly') === 0 || strcasecmp($name, 'Secure') === 0) {
				continue;
			}

			if (preg_match('/^(Path|Domain|Expires|Max-Age|SameSite)$/i', $name) === 1) {
				continue;
			}

			$byName[$name] = [
				'name'  => $name,
				'value' => trim($value),
			];
		}

		return array_values($byName);
	}

}
