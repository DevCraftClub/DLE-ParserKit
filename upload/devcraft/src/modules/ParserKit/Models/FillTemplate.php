<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Models;

use DateTimeImmutable;
use Cycle\Annotated\Annotation\Column;
use Cycle\Annotated\Annotation\Entity;
use Cycle\Annotated\Annotation\Table\Index;
use DevCraft\Core\Abstracts\AbstractEntity;
use DevCraft\Modules\ParserKit\Repositories\FillTemplateRepository;

/**
 * Шаблон заполнения новости (`{prefix}_parserkit_templates`).
 */
#[Entity(role: 'parserkit_template', repository: FillTemplateRepository::class, table: 'parserkit_templates')]
#[Index(columns: ['donor_id', 'name'], unique: true, name: 'idx_parserkit_tpl_donor_name')]
#[Index(columns: ['donor_id'], name: 'idx_parserkit_tpl_donor')]
class FillTemplate extends AbstractEntity {

	#[Column(type: 'integer', unsigned: true)]
	public int $donor_id = 0;

	#[Column(type: 'string(150)')]
	public string $name = '';

	/** JSON-условия отбора. */
	#[Column(type: 'text')]
	public string $condition = '[]';

	#[Column(type: 'string(10)', default: 'and')]
	public string $condition_relation = 'and';

	#[Column(type: 'string(50)', default: 'addnews,editnews')]
	public string $template_type = 'addnews,editnews';

	/** JSON: {nodes,edges,primaryKeyPath,mappings}. */
	#[Column(type: 'text')]
	public string $field_graph = '{}';

	#[Column(type: 'string(255)', default: '')]
	public string $primary_key_path = '';

	/** Выражение подписи пункта списка. Пустая строка — показывать ключ. У TEXT нет значения по умолчанию в SQL. */
	#[Column(type: 'text')]
	public string $list_label_expr = '';

	#[Column(type: 'boolean', default: false)]
	public bool $has_broken_tags = false;

	#[Column(type: 'boolean', default: true)]
	public bool $active = true;

	public function __construct() {
		$this->createdAt = new DateTimeImmutable();
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function getConditionArray(): array {
		$decoded = json_decode($this->condition, true);

		return is_array($decoded)? $decoded : [];
	}

	/**
	 * @param   list<array<string, mixed>>  $conditions
	 */
	public function setConditionArray(array $conditions): void {
		$this->condition = (string) json_encode($conditions, JSON_UNESCAPED_UNICODE);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getFieldGraphArray(): array {
		$decoded = json_decode($this->field_graph, true);

		return is_array($decoded)? $decoded : [];
	}

	/**
	 * @param   array<string, mixed>  $graph
	 */
	public function setFieldGraphArray(array $graph): void {
		unset($graph['nodes'], $graph['edges']);
		$this->field_graph = (string) json_encode($graph, JSON_UNESCAPED_UNICODE);
	}

	/**
	 * @return list<string>
	 */
	public function typeList(): array {
		$parts = array_map('trim', explode(',', $this->template_type));

		return array_values(array_filter($parts, static fn(string $v): bool => $v !== ''));
	}

	public function getColumnVal(string $name): mixed {
		return match ($name) {
			'id'                 => $this->id(),
			'donor_id'           => $this->donor_id,
			'name'               => $this->name,
			'condition'          => $this->condition,
			'condition_relation' => $this->condition_relation,
			'template_type'      => $this->template_type,
			'field_graph'        => $this->field_graph,
			'primary_key_path'   => $this->primary_key_path,
			'list_label_expr'    => $this->list_label_expr,
			'has_broken_tags'    => $this->has_broken_tags,
			'active'             => $this->active,
			default              => parent::getColumnVal($name),
		};
	}

}
