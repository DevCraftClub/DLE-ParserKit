<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Donor;

use DevCraft\Modules\ParserKit\Donor\Feed\FeedDonorDriver;
use RuntimeException;

/**
 * Реестр драйверов доноров.
 */
final class DonorDriverRegistry {

	/** @var array<string, DonorDriverInterface>|null */
	private static ?array $drivers = NULL;

	/**
	 * Читает закэшированный ответ донора.
	 */
	public static function get(string $code): DonorDriverInterface {
		$all = self::all();

		if (!isset($all[$code])) {
			throw new RuntimeException(__('Неизвестный тип донора: ') . $code);
		}

		return $all[$code];
	}

	/**
	 * @return array<string, DonorDriverInterface>
	 */
	public static function all(): array {
		if (self::$drivers === NULL) {
			$feed          = new FeedDonorDriver();
			self::$drivers = [
				$feed->code() => $feed,
			];
		}

		return self::$drivers;
	}

}
