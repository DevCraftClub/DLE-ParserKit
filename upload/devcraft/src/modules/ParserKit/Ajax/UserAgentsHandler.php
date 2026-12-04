<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Ajax;

use DevCraft\Core\Http\AjaxRequest;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Core\Interfaces\ResponseInterface;
use DevCraft\Modules\ParserKit\Models\UserAgent;
use DevCraft\Modules\ParserKit\Services\UserAgent\UserAgentPoolService;

/**
 * Пул User-Agent: список, генерация, разбор, ротация.
 */
final class UserAgentsHandler implements AjaxHandlerInterface {

	/**
	 * Точка входа: разбор запроса и ответ.
	 *
	 * @param   AjaxRequest  $request  AJAX-запрос.
	 *
	 * @return ResponseInterface HTTP/JSON-ответ для AJAX.
	 */
	public function handle(AjaxRequest $request): ResponseInterface {
		return match ($request->method) {
			'ua_list'       => $this->list(),
			'ua_generate'   => $this->generate($request),
			'ua_parse'      => $this->parse($request),
			'ua_add'        => $this->add($request),
			'ua_save'       => $this->save($request),
			'ua_delete'     => $this->delete($request),
			'ua_rotate_now' => $this->rotateNow(),
			'ua_rotate'     => $this->rotateCron($request),
			default         => JsonResponse::fail(__('Ошибка'), __('Неизвестный метод'), 'not_found', 404),
		};
	}

	/**
	 * Возвращает список пользовательских агентов.
	 *
	 * @return ResponseInterface HTTP/JSON-ответ для AJAX.
	 */
	private function list(): ResponseInterface {
		$pool = new UserAgentPoolService();

		return JsonResponse::ok([
			'count' => $pool->count(),
			'items' => $pool->listRows(),
		]);
	}

	/**
	 * Генерирует одну строку User-Agent через API.
	 *
	 * @param   AjaxRequest  $request  AJAX-запрос.
	 *
	 * @return ResponseInterface
	 */
	private function generate(AjaxRequest $request): ResponseInterface {
		$n      = max(1, (int) ($request->data['n'] ?? 1));
		$result = (new UserAgentPoolService())->generateMany($n);

		if (!$result['ok']) {
			return JsonResponse::fail(__('Ошибка'), (string) ($result['error'] ?? __('Ошибка генерации')), 'validation', 422);
		}

		return JsonResponse::ok([
			'added' => $result['added'],
			'items' => $result['items'],
		]);
	}

	/**
	 * Разбирает переданные строки User-Agent и возвращает метаданные.
	 *
	 * @param   AjaxRequest  $request  AJAX-запрос.
	 *
	 * @return ResponseInterface HTTP/JSON-ответ для AJAX.
	 */
	private function parse(AjaxRequest $request): ResponseInterface {
		$raw = $request->data['lines'] ?? $request->data['text'] ?? '';

		if (is_string($raw)) {
			$lines = preg_split('/\R/u', $raw) ? : [];
		} elseif (is_array($raw)) {
			$lines = $raw;
		} else {
			$lines = [];
		}

		$parsed = (new UserAgentPoolService())->parseLines($lines);

		return JsonResponse::ok(['items' => $parsed]);
	}

	/**
	 * Добавляет запись пользовательского агента.
	 *
	 * @param   AjaxRequest  $request  Данные HTTP-запроса.
	 *
	 * @return ResponseInterface Экземпляр ResponseInterface.
	 */
	private function add(AjaxRequest $request): ResponseInterface {
		$pool      = new UserAgentPoolService();
		$ua        = trim((string) ($request->data['additional_info'] ?? $request->data['user_agent'] ?? ''));
		$source    = trim((string) ($request->data['ua_source'] ?? ''));
		$parseMeta = !isset($request->data['parse']) || !empty($request->data['parse']);
		$autoRenew = !empty($request->data['auto_renew']);
		$os        = $this->listField($request->data['operating_system'] ?? NULL);
		$browsers  = $this->listField($request->data['browser'] ?? NULL);
		$devices   = $this->listField($request->data['device'] ?? NULL);

		if ($ua === '') {
			$raw = $request->data['lines'] ?? '';

			if (is_string($raw)) {
				$lines = preg_split('/\R/u', $raw) ? : [];
			} elseif (is_array($raw)) {
				$lines = $raw;
			} else {
				$lines = [];
			}

			$added      = [];
			$lineSource = $parseMeta ? 'local' : 'custom';

			foreach ($lines as $line) {
				$row = $pool->addEntry(trim((string) $line), $lineSource, $parseMeta, FALSE);

				if ($row !== NULL) {
					$added[] = $row->id();
				}
			}

			return JsonResponse::ok(['added' => count($added), 'ids' => $added]);
		}

		if ($source === '' || !in_array($source, UserAgent::SOURCES, TRUE)) {
			$source = $parseMeta ? 'local' : 'custom';
		}

		$row = $pool->addEntry($ua, $source, $parseMeta, $autoRenew, $os, $browsers, $devices);

		if ($row === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Такая строка уже есть в пуле или пустая'), 'validation', 422);
		}

		return JsonResponse::ok([
			'id'   => $row->id(),
			'item' => [
				'id'               => $row->id(),
				'operating_system' => $row->getOperatingSystems(),
				'browser'          => $row->getBrowsers(),
				'device'           => $row->getDevices(),
				'additional_info'  => $row->additional_info,
				'ua_source'        => $row->ua_source,
				'auto_renew'       => $row->auto_renew,
				'ua_string'        => $row->generateUaString(),
			],
		]);
	}

	/**
	 * Сохраняет изменения записи пользовательского агента.
	 *
	 * @param   AjaxRequest  $request  Данные HTTP-запроса.
	 *
	 * @return ResponseInterface Экземпляр ResponseInterface.
	 */
	private function save(AjaxRequest $request): ResponseInterface {
		$id = (int) ($request->data['id'] ?? 0);

		if ($id <= 0) {
			return JsonResponse::fail(__('Ошибка'), __('Не указан id'), 'validation', 422);
		}

		$ok = (new UserAgentPoolService())->updateEntry(
			$id,
			$this->listField($request->data['operating_system'] ?? NULL),
			$this->listField($request->data['browser'] ?? NULL),
			$this->listField($request->data['device'] ?? NULL),
			isset($request->data['additional_info']) ? trim((string) $request->data['additional_info']) : NULL,
			isset($request->data['ua_source']) ? trim((string) $request->data['ua_source']) : NULL,
			array_key_exists('auto_renew', $request->data) ? !empty($request->data['auto_renew']) : NULL,
		);

		if (!$ok) {
			return JsonResponse::fail(__('Ошибка'), __('Запись не найдена'), 'not_found', 404);
		}

		return JsonResponse::ok(['id' => $id]);
	}

	/**
	 * Удаляет запись пользовательского агента.
	 *
	 * @param   AjaxRequest  $request  Данные HTTP-запроса.
	 *
	 * @return ResponseInterface Экземпляр ResponseInterface.
	 */
	private function delete(AjaxRequest $request): ResponseInterface {
		$ids = $request->data['ids'] ?? $request->data['id'] ?? [];

		if (!is_array($ids)) {
			$ids = [(int) $ids];
		}

		$deleted = (new UserAgentPoolService())->deleteIds(array_map(intval(...), $ids));

		return JsonResponse::ok(['deleted' => $deleted]);
	}

	/**
	 * Немедленно ротирует User-Agent.
	 *
	 * @return ResponseInterface Экземпляр ResponseInterface.
	 */
	private function rotateNow(): ResponseInterface {
		$result = (new UserAgentPoolService())->rotate();

		if (!$result['ok']) {
			return JsonResponse::fail(__('Ошибка'), $result['message'], 'validation', 422);
		}

		return JsonResponse::ok($result);
	}

	/**
	 * Запускает ротацию User-Agent по расписанию cron.
	 *
	 * @param   AjaxRequest  $request  Данные HTTP-запроса.
	 *
	 * @return ResponseInterface Экземпляр ResponseInterface.
	 */
	private function rotateCron(AjaxRequest $request): ResponseInterface {
		$pool     = new UserAgentPoolService();
		$config   = $pool->moduleConfig();
		$expected = trim((string) ($config['ua_cron_token'] ?? ''));
		// P5: секрет только из тела POST или заголовка — не из query (логи прокси/Referer).
		$headerToken = trim((string) ($_SERVER['HTTP_X_PARSERKIT_CRON'] ?? ''));
		$token       = trim((string) ($request->data['token'] ?? $headerToken));

		if ($expected === '' || $token === '' || !hash_equals($expected, $token)) {
			return JsonResponse::fail(__('Ошибка'), __('Неверный или пустой секрет крона'), 'forbidden', 403);
		}

		$result = $pool->rotate();

		return JsonResponse::ok($result, $result['message']);
	}

	/**
	 * Разбирает поле списка из AJAX (строка/массив).
	 *
	 * @param   mixed  $raw  Сырые данные.
	 *
	 * @return ?array
	 */
	private function listField(mixed $raw): ?array {
		if ($raw === NULL) {
			return NULL;
		}

		if (is_string($raw)) {
			$raw = preg_split('/\s*,\s*/u', $raw) ? : [];
		}

		if (!is_array($raw)) {
			return NULL;
		}

		$out = [];

		foreach ($raw as $item) {
			$item = trim((string) $item);

			if ($item !== '') {
				$out[] = $item;
			}
		}

		return $out;
	}

}
