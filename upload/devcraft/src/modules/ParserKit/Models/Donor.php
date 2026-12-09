<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Models;

use DateTimeImmutable;
use Cycle\Annotated\Annotation\Column;
use Cycle\Annotated\Annotation\Entity;
use Cycle\Annotated\Annotation\Relation\HasMany;
use Cycle\Annotated\Annotation\Table\Index;
use DevCraft\Core\Abstracts\AbstractEntity;
use DevCraft\Modules\ParserKit\Repositories\DonorRepository;
use DevCraft\Modules\ParserKit\Services\DonorRequestAuth;
use DevCraft\Modules\ParserKit\Services\DonorRequestContext;
use DevCraft\Modules\ParserKit\Services\Dto\DiscoveredField;

/**
 * Донор разбора (`{prefix}_parserkit_donors`).
 */
#[Entity(role: 'parserkit_donor', repository: DonorRepository::class, table: 'parserkit_donors')]
#[Index(columns: ['name'], unique: TRUE, name: 'idx_parserkit_donor_name')]
class Donor extends AbstractEntity {

	#[Column(type: 'string(150)')]
	public string $name = '';

	#[Column(type: 'string(500)')]
	public string $url = '';

	#[Column(type: 'string(32)', default: 'feed')]
	public string $parse_type = 'feed';

	#[Column(type: 'string(16)', default: 'fixed')]
	public string $user_agent_mode = 'fixed';

	#[Column(type: 'string(512)', nullable: TRUE)]
	public ?string $user_agent_custom = NULL;

	/** JSON набора способов входа. */
	#[Column(type: 'text')]
	public string $auth_json = '{}';

	/** JSON общего HTTP-контекста (header/query/body/cookies/proxy). */
	#[Column(type: 'text')]
	public string $request_context_json = '{}';

	#[Column(type: 'boolean', default: FALSE)]
	public bool $allow_all_records = FALSE;

	#[Column(type: 'boolean', default: TRUE)]
	public bool $active = TRUE;

	/**
	 * Схемы запроса этого донора.
	 *
	 * @var list<RequestSchema>
	 */
	#[HasMany(
		target     : RequestSchema::class,
		outerKey   : 'donor_id',
		orderBy    : ['sort_order' => 'ASC'],
		fkCreate   : FALSE,
		indexCreate: FALSE,
	)]
	public array $requestSchemas = [];

	/**
	 * Создаёт экземпляр.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function __construct() {
		$this->createdAt = new DateTimeImmutable();
	}

	/**
	 * Поля всех схем запроса донора.
	 *
	 * @return list<array{path:string,label:string,sample:?string,present:bool,role:string,is_terminal:bool,alias:?string,data_type:string}>
	 */
	public function getSchemaFields(): array {
		$out = [];

		foreach ($this->requestSchemas as $schema) {
			if (!$schema instanceof RequestSchema) {
				continue;
			}

			foreach ($schema->schemaFields() as $field) {
				$out[] = $field;
			}
		}

		return DiscoveredField::dedupeList($out);
	}

	/**
	 * Набор способов входа: галка случайного выбора и список способов.
	 *
	 * @return array{random:bool,methods:list<array<string, mixed>>}
	 */
	public function authPool(): array {
		$decoded = json_decode($this->auth_json, TRUE);

		return (new DonorRequestAuth())->normalizePool(is_array($decoded) ? $decoded : []);
	}

	/**
	 * Заменяет набор способов входа донора.
	 *
	 * @param   array  $pool  Массив параметров.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function replaceAuthPool(array $pool): void {
		$auth            = new DonorRequestAuth();
		$normalized      = $auth->sealPool($auth->normalizePool($pool));
		$this->auth_json = (string) json_encode($normalized, JSON_UNESCAPED_UNICODE);
	}

	/**
	 * Общий HTTP-контекст донора (shell).
	 *
	 * @return array{
	 *     headers:list<array<string,string>>,
	 *     params:list<array<string,string>>,
	 *     body:list<array<string,string>>,
	 *     cookies:list<array{name:string,value:string}>,
	 *     proxy:array{mode:string,fixed_id:?int}
	 * }
	 */
	public function requestContext(): array {
		$decoded = json_decode($this->request_context_json, TRUE);

		return (new DonorRequestContext())->normalize(is_array($decoded) ? $decoded : []);
	}

	/**
	 * Заменяет общий HTTP-контекст донора.
	 *
	 * @param   array  $context  Сырой контекст с формы/файла.
	 *
	 * @return void
	 */
	public function replaceRequestContext(array $context): void {
		$normalized                 = (new DonorRequestContext())->normalize($context);
		$this->request_context_json = (string) json_encode($normalized, JSON_UNESCAPED_UNICODE);
	}

	/**
	 * Первый включённый способ входа донора.
	 *
	 * @return array
	 */
	public function getAuth(): array {
		foreach ($this->authPool()['methods'] as $method) {
			if (!empty($method['enabled'])) {
				return $method;
			}
		}

		return (new DonorRequestAuth())->normalize(['type' => 'none']);
	}

	/**
	 * Заменяет единственный способ входа (legacy).
	 *
	 * @param   array  $auth  Данные авторизации.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function setAuth(array $auth): void {
		$this->replaceAuthPool($auth);
	}

	/**
	 * Схема запроса с данным префиксом.
	 *
	 * @param   string  $prefix  Префикс имени поля.
	 *
	 * @return ?RequestSchema Значение типа RequestSchema или null.
	 */
	public function schemaByPrefix(string $prefix): ?RequestSchema {
		foreach ($this->requestSchemas as $schema) {
			if ($schema instanceof RequestSchema && $schema->prefix === $prefix) {
				return $schema;
			}
		}

		return NULL;
	}

	/**
	 * Есть ли схема списка (query).
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	public function hasSchema(): bool {
		foreach ($this->requestSchemas as $schema) {
			if ($schema instanceof RequestSchema && $schema->fieldSchemaReady()) {
				return TRUE;
			}
		}

		return FALSE;
	}

	/**
	 * Есть ли схема карточки (single).
	 *
	 * @return bool true при успехе или выполнении условия, иначе false.
	 */
	public function hasCardSchema(): bool {
		return $this->schemaByPrefix(RequestSchema::PREFIX_SINGLE) !== NULL;
	}

	/**
	 * Значение колонки для списков и фильтров.
	 *
	 * @param   string  $name  Имя записи.
	 *
	 * @return mixed Значение типа mixed.
	 */
	public function getColumnVal(string $name): mixed {
		return match ($name) {
			'id'                => $this->id(),
			'name'              => $this->name,
			'url'               => $this->url,
			'parse_type'        => $this->parse_type,
			'user_agent_mode'   => $this->user_agent_mode,
			'user_agent_custom' => $this->user_agent_custom,
			'auth_json'             => $this->auth_json,
			'request_context_json'  => $this->request_context_json,
			'allow_all_records'     => $this->allow_all_records,
			'active'            => $this->active,
			default             => parent::getColumnVal($name),
		};
	}

}
