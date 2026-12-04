<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

/**
 * Уникальные имена для копий сущностей.
 */
final class CopyHelper {

	/**
	 * Строит уникальное имя копии с суффиксом.
	 *
	 * @param   string    $base     Базовый URL.
	 * @param   callable  $isTaken  Параметр метода.
	 *
	 * @return string Строковый результат.
	 */
	public static function uniqueName(string $base, callable $isTaken): string {
		$i = 1;

		do {
			$name = $i === 1
				? $base . ' (' . __('копия') . ')'
				: $base . ' (' . __('копия') . ' ' . $i . ')';
			$i++;
		} while($isTaken($name));

		return $name;
	}

}
