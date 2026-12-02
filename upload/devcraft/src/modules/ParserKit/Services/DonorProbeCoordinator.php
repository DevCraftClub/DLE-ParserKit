<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\Donor\DonorDriverRegistry;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\RequestSchema;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Services\Dto\ProbeResult;

/**
 * Опрос схем запроса донора.
 */
final class DonorProbeCoordinator {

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
			'user_agent'  => trim((string) ($config['http_user_agent'] ?? 'DLE-ParserKit/210.1.0')),
		];
	}

	/**
	 * Опрос одной схемы запроса кругом способов входа.
	 * 401, 403 и ошибка выдачи ключа пишутся на способ. Лишний запрос без входа не уходит.
	 *
	 * @param   array<string, mixed>  $formFields
	 *
	 * @return array{probe:ProbeResult}
	 */
	public function fetchSchema(Donor $donor, RequestSchema $schema, string $phrase, array $formFields = []): array {
		$auth    = new DonorRequestAuth();
		$builder = new DonorRequestBuilder();
		$pool    = $donor->authPool();
		$order   = $auth->attemptOrder($pool);
		$methods = $pool['methods'];
		$base    = $this->moduleOptions();
		$driver  = DonorDriverRegistry::get($donor->parse_type);
		$last    = new ProbeResult(status: 'error', error: __('Запрос не выполнен'));
		$tries   = $order !== []? $order : [['index' => -1, 'method' => ['type' => 'none']]];

		foreach($tries as $try) {
			$index  = $try['index'];
			$method = $try['method'];
			$built  = $builder->buildForSchema($donor, $schema, $phrase, $formFields, $method);
			$options = $base;
			$options['user_agent']   = $built['user_agent'];
			$options['http_method']  = $built['method'];
			$options['http_headers'] = $built['headers'];
			$options['request_body'] = $built['body'];

			try {
				$applied = $auth->apply($method, $built['url'], $options);
				$probe   = $driver->probe($applied['url'], $applied['options']);
			} catch(\Throwable $e) {
				if($index >= 0) {
					$methods[$index]['last_error'] = $e->getMessage();
				}

				$last = new ProbeResult(status: 'error', error: $e->getMessage());

				continue;
			}

			if($probe->isSuccess()) {
				if($index >= 0) {
					$methods[$index]['last_error'] = '';
				}

				$donor->replaceAuthPool(['random' => $pool['random'], 'methods' => $methods]);

				return ['probe' => $probe];
			}

			if($index >= 0) {
				$methods[$index]['last_error'] = (string) $probe->error;
			}

			$last  = $probe;
			$retry = $index >= 0 && ($probe->http_code === 401 || $probe->http_code === 403);

			if(!$retry) {
				break;
			}
		}

		$donor->replaceAuthPool(['random' => $pool['random'], 'methods' => $methods]);

		return ['probe' => $last];
	}

}
