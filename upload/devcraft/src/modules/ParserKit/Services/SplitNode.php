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
	 * @param   array{value: AbstractExpression}  $nodes
	 * @param   array{by:string,start:int,end:?int,as:?string}  $attributes
	 */
	public function __construct(array $nodes, array $attributes, int $lineno) {
		parent::__construct($nodes, $attributes, $lineno);
	}

	/**
	 * Компиляция узла Twig в PHP.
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
