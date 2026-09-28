<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DateTimeImmutable;
use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\Donor\DonorDriverRegistry;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Services\Dto\SchemaSnapshot;

/**
 * Сохранение донора и оркестрация опроса схемы.
 */
final class DonorProbeCoordinator {

	public function __construct(
		private readonly BrokenTagService $brokenTagService = new BrokenTagService(),
	) {}

	/**
	 * @return array{donor:Donor,snapshot:?SchemaSnapshot,probe_error:?string}
	 */
	public function saveDonor(
		DonorRepository $repo,
		?Donor $donor,
		string $name,
		string $url,
		?string $listNode,
		bool $runProbe,
	): array {
		$item = $donor ?? new Donor();
		$isNew = $donor === NULL;
		$item->name = $name;
		$item->url = $url;
		$item->parse_type = 'feed';
		$item->list_node = $listNode !== ''? $listNode : NULL;

		if(!$runProbe) {
			$repo->saveEntity($item);

			return ['donor' => $item, 'snapshot' => NULL, 'probe_error' => NULL];
		}

		$result = $this->probeDonor($item, $isNew);
		$repo->saveEntity($item);
		$this->brokenTagService->refreshForDonor($item);

		return $result;
	}

	/**
	 * @return array{donor:Donor,snapshot:?SchemaSnapshot,probe_error:?string}
	 */
	public function probeExisting(Donor $donor): array {
		$result = $this->probeDonor($donor, false);

		return $result;
	}

	/**
	 * @return array{donor:Donor,snapshot:?SchemaSnapshot,probe_error:?string}
	 */
	private function probeDonor(Donor $donor, bool $isFirstSave): array {
		$options = $this->moduleOptions();
		$driver = DonorDriverRegistry::get($donor->parse_type);
		$probe = $driver->probe($donor->url, $options);
		$donor->last_probed_at = new DateTimeImmutable();

		if(!$probe->isSuccess()) {
			$donor->last_probe_status = 'error';
			$donor->last_probe_error = $probe->error;

			if($isFirstSave || !$donor->hasSchema()) {
				$donor->setSchemaFields([]);
			}

			return [
				'donor'       => $donor,
				'snapshot'    => NULL,
				'probe_error' => $probe->error,
			];
		}

		try {
			$snapshot = $driver->discoverSchema($probe, $donor->list_node);
			$donor->last_probe_status = 'success';
			$donor->last_probe_error = NULL;
			$donor->setSchemaFields($snapshot->fieldsToArray());

			if($donor->list_node === NULL && $snapshot->list_node !== '') {
				// list_node override не задан — оставляем null, эвристика в драйвере
			}

			return [
				'donor'       => $donor,
				'snapshot'    => $snapshot,
				'probe_error' => NULL,
			];
		} catch(\Throwable $e) {
			$donor->last_probe_status = 'error';
			$donor->last_probe_error = $e->getMessage();

			if($isFirstSave || !$donor->hasSchema()) {
				$donor->setSchemaFields([]);
			}

			return [
				'donor'       => $donor,
				'snapshot'    => NULL,
				'probe_error' => $e->getMessage(),
			];
		}
	}

	/**
	 * @return array{timeout_sec:int,max_bytes:int,max_items:int,user_agent:string}
	 */
	public function moduleOptions(): array {
		$config = DataManager::getConfig(ParserKitIdentity::code());
		$config = is_array($config)? $config : [];

		return [
			'timeout_sec' => max(1, (int) ($config['probe_timeout_sec'] ?? 30)),
			'max_bytes'   => max(1024, (int) ($config['probe_max_bytes'] ?? 2097152)),
			'max_items'   => max(1, (int) ($config['probe_max_items'] ?? 100)),
			'user_agent'  => trim((string) ($config['http_user_agent'] ?? 'DLE-ParserKit/200')),
		];
	}

}
