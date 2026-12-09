<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Pages;

use DevCraft\Core\Application;
use DevCraft\Core\Abstracts\AbstractPage;
use DevCraft\Core\Support\DataManager;
use DevCraft\Modules\ParserKit\Models\Donor;
use DevCraft\Modules\ParserKit\Models\RequestSchema;
use DevCraft\Modules\ParserKit\ParserKitIdentity;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Services\ConfigExchange;
use DevCraft\Modules\ParserKit\Services\DonorRequestContext;
use DevCraft\Modules\ParserKit\Services\NewsFormFieldCatalog;
use DevCraft\Modules\ParserKit\Services\Proxy\ProxyPoolService;
use DevCraft\Modules\ParserKit\Services\UserAgent\UserAgentGeneratorFactory;
use Throwable;

/**
 * Создание / редактирование донора.
 */
final class EditDonorPage extends AbstractPage {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @return array Массив результата.
	 */
	public function handle(): array {
		$id = (int) ($_GET['id'] ?? 0);
		/** @var DonorRepository $repo */
		$repo = Application::instance()->database()->repository(Donor::class);
		/** @var Donor|null $item */
		$item = $id > 0 ? $repo->findOneById($id) : NULL;
		$mod  = ParserKitIdentity::mod();

		$this->addBreadcrumb(__('Доноры'), '?mod=' . $mod . '&action=donors');
		$this->addBreadcrumb($item ? __('Редактирование') : __('Новый донор'));

		$schemas = $this->viewSchemas($item);
		$pool    = (new ConfigExchange())->publicPool($item?->authPool() ?? ['random' => FALSE, 'methods' => []]);
		$config  = DataManager::getConfig(ParserKitIdentity::code());
		$config  = is_array($config) ? $config : [];

		return [
			'view' => 'parserkit/edit_donor.twig',
			'data' => [
				'page_title'      => $item ? __('Редактирование донора') : __('Новый донор'),
				'item'            => [
					'id'                => $item?->id() ?? 0,
					'name'              => $item?->name ?? '',
					'url'               => $item?->url ?? '',
					'active'            => $item?->active ?? TRUE,
					'allow_all_records' => $item?->allow_all_records ?? FALSE,
					'user_agent_mode'   => $item?->user_agent_mode ?? 'fixed',
					'user_agent_custom' => $item?->user_agent_custom ?? '',
					'last_probe_status' => $schemas[0]['probe_status'] ?? 'never',
					'last_probe_error'  => $schemas[0]['probe_error'] ?? '',
				],
				'shell'           => [
					'donor_id'         => $item?->id() ?? 0,
					'auth'             => $pool,
					'request_context'  => $item?->requestContext() ?? (new DonorRequestContext())->empty(),
					'schemas'          => $schemas,
					'search_fields'    => NewsFormFieldCatalog::searchOptions(),
					'param_fields'     => NewsFormFieldCatalog::paramOptions(),
					'proxy_options'    => (new ProxyPoolService())->listRows(200),
				],
				'ua_can_generate' => (new UserAgentGeneratorFactory())->canGenerate($config),
				'list_url'        => '?mod=' . $mod . '&action=donors',
			],
		];
	}

	/**
	 * Схемы запроса для формы. Если строк ещё нет, список собирается из старых полей донора.
	 *
	 * @param   ?Donor  $item  Параметр метода.
	 *
	 * @return array Массив результата.
	 */
	private function viewSchemas(?Donor $item): array {
		if ($item !== NULL) {
			try {
				$stored = [];

				foreach ($item->requestSchemas as $schema) {
					if ($schema instanceof RequestSchema) {
						$stored[] = $this->schemaRow($schema);
					}
				}

				if ($stored !== []) {
					return $stored;
				}
			} catch (Throwable) {
				// Таблица ещё не создана — показываем старые поля.
			}
		}

		return $this->legacySchemas($item);
	}

	/**
	 * Одна строка схемы для UI.
	 *
	 * @param   RequestSchema  $schema  Схема запроса.
	 *
	 * @return array
	 */
	private function schemaRow(RequestSchema $schema): array {
		return [
			'id'                   => $schema->id(),
			'kind'                 => $schema->kind,
			'cardinality'          => $schema->cardinality,
			'prefix'               => $schema->prefix,
			'title'                => $schema->title,
			'endpoint'             => str_replace('{key}', '{search}', $schema->endpoint),
			'http_method'          => $schema->http_method,
			'context_mode'         => $schema->context_mode !== '' ? $schema->context_mode : 'own',
			'params'               => $schema->requestParams(),
			'headers'              => $schema->requestHeaders(),
			'body'                 => $schema->bodyRows(),
			'search_source'        => $schema->search_source,
			'search_schema_prefix' => $schema->search_schema_prefix,
			'search_default'       => $schema->search_default ?? '',
			'primary_key_path'     => $schema->primary_key_path ?? '',
			'list_node'            => $schema->list_node ?? '',
			'fields'               => $schema->schemaFields(),
			'probe_status'         => $schema->last_probe_status,
			'probe_error'          => $schema->last_probe_error ?? '',
			'locked'               => $schema->prefixLocked(),
		];
	}

	/**
	 * Пустая схема списка для нового донора.
	 *
	 * @param   ?Donor  $item  Параметр метода.
	 *
	 * @return array Массив результата.
	 */
	private function legacySchemas(?Donor $item): array {
		return [
			[
				'id'                   => 0,
				'kind'                 => RequestSchema::KIND_LIST,
				'cardinality'          => RequestSchema::MANY,
				'prefix'               => RequestSchema::PREFIX_QUERY,
				'title'                => 'Список',
				'endpoint'             => '',
				'http_method'          => 'GET',
				'context_mode'         => 'own',
				'params'               => [],
				'headers'              => [],
				'body'                 => [],
				'search_source'        => 'title',
				'search_schema_prefix' => '',
				'search_default'       => '',
				'primary_key_path'     => '',
				'list_node'            => '',
				'fields'               => [],
				'probe_status'         => 'never',
				'probe_error'          => '',
				'locked'               => TRUE,
			],
		];
	}

}
