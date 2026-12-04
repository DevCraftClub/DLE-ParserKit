<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Services;

use Twig\Node\Node;
use Twig\Token;
use Twig\TokenParser\AbstractTokenParser;

/**
 * Разбор {% split value=… by=… as=… start=… end=… %}.
 */
final class SplitTokenParser extends AbstractTokenParser {

	/**
	 * Разбор токена Twig.
	 *
	 * @param   Token  $token  Параметр метода.
	 *
	 * @return Node Узел Twig (возможно изменённый).
	 */
	public function parse(Token $token): Node {
		$lineno     = $token->getLine();
		$stream     = $this->parser->getStream();
		$nodes      = [];
		$attributes = [
			'by'    => ',',
			'start' => 0,
			'end'   => NULL,
			'as'    => NULL,
		];

		while (!$stream->test(Token::BLOCK_END_TYPE)) {
			$name = $stream->expect(Token::NAME_TYPE)->getValue();
			$stream->expect(Token::OPERATOR_TYPE, '=');

			if ($name === 'value') {
				$nodes['value'] = $this->parser->getExpressionParser()->parseExpression();

				continue;
			}

			if ($name === 'by') {
				$attributes['by'] = (string) $stream->expect(Token::STRING_TYPE)->getValue();

				continue;
			}

			if ($name === 'as') {
				$attributes['as'] = (string) $stream->expect(Token::STRING_TYPE)->getValue();

				continue;
			}

			if ($name === 'start') {
				$attributes['start'] = (int) $stream->expect(Token::NUMBER_TYPE)->getValue();

				continue;
			}

			if ($name === 'end') {
				$attributes['end'] = (int) $stream->expect(Token::NUMBER_TYPE)->getValue();

				continue;
			}

			throw new \Twig\Error\SyntaxError(
				__('Неизвестный атрибут split «{name}»', ['{name}' => $name]),
				$stream->getCurrent()->getLine(),
				$stream->getSourceContext(),
			);
		}

		$stream->expect(Token::BLOCK_END_TYPE);

		if (!isset($nodes['value'])) {
			throw new \Twig\Error\SyntaxError(
				__('У split нужен атрибут value'),
				$lineno,
				$stream->getSourceContext(),
			);
		}

		return new SplitNode($nodes, $attributes, $lineno);
	}

	/**
	 * Имя тега Twig.
	 *
	 * @return string Строковый результат.
	 */
	public function getTag(): string {
		return 'split';
	}

}
