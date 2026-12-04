<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services\Twig;

use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Node\Expression\Binary\RangeBinary;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\ForNode;
use Twig\Node\Node;
use Twig\Node\SetNode;
use Twig\NodeVisitor\NodeVisitorInterface;

/**
 * Ограничивает диапазоны `..`, глубину `for` и `set` внутри циклов (защита от DoS в шаблонах значений).
 */
final class ResourceGuardVisitor implements NodeVisitorInterface {

	private const int MAX_RANGE      = 1_000;
	private const int MAX_LOOP_DEPTH = 2;

	private int $loopDepth = 0;

	/**
	 * Входит в узел дерева Twig и проверяет диапазоны, циклы и присвоения.
	 *
	 * @param   Node         $node  Узел дерева Twig.
	 * @param   Environment  $env   Окружение Twig.
	 *
	 * @return Node Узел Twig (возможно изменённый).
	 */
	public function enterNode(Node $node, Environment $env): Node {
		if($node instanceof RangeBinary) {
			$left  = $node->getNode('left');
			$right = $node->getNode('right');

			if(!$left instanceof ConstantExpression || !$right instanceof ConstantExpression) {
				throw new SyntaxError('Область только с постоянными числами', $node->getTemplateLine());
			}

			$span = abs((int) $right->getAttribute('value') - (int) $left->getAttribute('value'));

			if($span > self::MAX_RANGE) {
				throw new SyntaxError('Область слишком велика (макс. ' . self::MAX_RANGE . ')', $node->getTemplateLine());
			}
		}

		if($node instanceof ForNode) {
			++$this->loopDepth;

			if($this->loopDepth > self::MAX_LOOP_DEPTH) {
				throw new SyntaxError('Слишком глубокая вложенность циклов', $node->getTemplateLine());
			}
		}

		if($node instanceof SetNode && $this->loopDepth > 0) {
			throw new SyntaxError('Присвоение внутри цикла запрещено', $node->getTemplateLine());
		}

		return $node;
	}

	/**
	 * Выходит из узла дерева Twig и уменьшает глубину цикла при `for`.
	 *
	 * @param   Node         $node  Узел дерева Twig.
	 * @param   Environment  $env   Окружение Twig.
	 *
	 * @return ?Node Значение типа Node или null.
	 */
	public function leaveNode(Node $node, Environment $env): ?Node {
		if($node instanceof ForNode) {
			--$this->loopDepth;
		}

		return $node;
	}

	/**
	 * Возвращает приоритет посетителя в цепочке Twig.
	 *
	 * @return int Целое число.
	 */
	public function getPriority(): int {
		return 0;
	}

}
