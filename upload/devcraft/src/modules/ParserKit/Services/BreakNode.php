<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Node\Node;

/**
 * Узел тега break: внутри цикла пишет остановку PHP.
 */
#[YieldReady]
final class BreakNode extends Node {

	/**
	 * Создаёт экземпляр.
	 */
	public function __construct(int $lineno) {
		parent::__construct([], [], $lineno);
	}

	/**
	 * Компиляция узла Twig в PHP.
	 */
	public function compile(Compiler $compiler): void {
		$compiler
			->addDebugInfo($this)
			->write("break;\n");
	}

}
