<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Node;

/**
 * Узел {% split %}: печатает склеенное значение.
 */
#[YieldReady]
final class SplitNode extends Node {

	/**
	 * Создаёт узел Twig для тега split.
	 *
	 * @param   array  $nodes       Ассоциативный массив или список.
	 * @param   array  $attributes  Ассоциативный массив или список.
	 * @param   int    $lineno      Целое число.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function __construct(array $nodes, array $attributes, int $lineno) {
		parent::__construct($nodes, $attributes, $lineno);
	}

	/**
	 * Компиляция узла Twig в PHP.
	 *
	 * @param   Compiler  $compiler  Параметр метода.
	 *
	 * @return void Ничего не возвращает.
	 */
	public function compile(Compiler $compiler): void {
		$compiler
			->addDebugInfo($this)
			->write('yield ')
			->raw('\\' . SplitRuntime::class . '::format(')
			->subcompile($this->getNode('value'))
			->raw(', ')
			->repr($this->getAttribute('by'))
			->raw(', ')
			->repr($this->getAttribute('start'))
			->raw(', ')
			->repr($this->getAttribute('end'))
			->raw(', ')
			->repr($this->getAttribute('as'))
			->raw(", \$context);\n");
	}

}
