<?php

declare(strict_types=1);

namespace DevCraft\Modules\ParserKit\Ajax;

use DevCraft\Core\Http\AjaxRequest;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Core\Interfaces\ResponseInterface;
use DevCraft\Modules\ParserKit\Services\Proxy\ProxyPoolService;
use InvalidArgumentException;

/**
 * CRUD пула прокси.
 */
final class ProxiesHandler implements AjaxHandlerInterface {

	public function handle(AjaxRequest $request): ResponseInterface {
		return match ($request->method) {
			'proxy_list'   => $this->list(),
			'proxy_add'    => $this->add($request),
			'proxy_save'   => $this->save($request),
			'proxy_delete' => $this->delete($request),
			default        => JsonResponse::fail(__('Ошибка'), __('Неизвестный метод'), 'not_found', 404),
		};
	}

	private function list(): ResponseInterface {
		$pool = new ProxyPoolService();

		return JsonResponse::ok([
			'count' => $pool->count(),
			'items' => $pool->listRows(),
		]);
	}

	private function add(AjaxRequest $request): ResponseInterface {
		try {
			$row = (new ProxyPoolService())->add($request->data);
		} catch (InvalidArgumentException $e) {
			return JsonResponse::fail(__('Ошибка'), $e->getMessage(), 'validation', 422);
		}

		return JsonResponse::ok([
			'id'   => $row->id(),
			'item' => $row->toListRow(),
		]);
	}

	private function save(AjaxRequest $request): ResponseInterface {
		$id = (int) ($request->data['id'] ?? 0);

		if ($id <= 0) {
			return JsonResponse::fail(__('Ошибка'), __('Не указан id'), 'validation', 422);
		}

		try {
			$row = (new ProxyPoolService())->update($id, $request->data);
		} catch (InvalidArgumentException $e) {
			$code = $e->getMessage() === 'Прокси не найден' ? 404 : 422;

			return JsonResponse::fail(__('Ошибка'), $e->getMessage(), $code === 404 ? 'not_found' : 'validation', $code);
		}

		return JsonResponse::ok([
			'id'   => $row->id(),
			'item' => $row->toListRow(),
		]);
	}

	private function delete(AjaxRequest $request): ResponseInterface {
		$ids = $request->data['ids'] ?? $request->data['id'] ?? [];

		if (!is_array($ids)) {
			$ids = [$ids];
		}

		$deleted = (new ProxyPoolService())->deleteIds($ids);

		return JsonResponse::ok(['deleted' => $deleted]);
	}

}
