<?php

/**
 * Вставка панели ParserKit на форму add/edit news (админка).
 *
 * include через install.xml → engine/inc/addnews.php / editnews.php.
 */
if(!defined('DATALIFEENGINE') || !defined('LOGGED_IN')) {
	die('Hacking attempt!');
}

/**
 * HTML-блок заполнения из донора на форме новости + скрипт вызова public Ajax.
 */
function parserkitNewsFormHtml(string $context = 'admin'): string {
	$event = $context === 'editnews' ? 'editnews' : 'addnews';
	$ajaxBase = '/devcraft/ajax.php';

	if(!empty($GLOBALS['config']['http_home_url'])) {
		$ajaxBase = rtrim((string) $GLOBALS['config']['http_home_url'], '/') . '/devcraft/ajax.php';
	}

	ob_start();
	?>
	<div class="form-group parserkit-news-panel" id="parserkit-news-panel" data-pk-event="<?= htmlspecialchars($event, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-pk-ajax="<?= htmlspecialchars($ajaxBase, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
		<label class="control-label col-sm-2">ParserKit</label>
		<div class="col-sm-10">
			<div class="well well-sm">
				<div class="form-inline" style="margin-bottom:8px;">
					<select id="parserkit-fill-donor" class="form-control" style="min-width:220px;">
						<option value="">— <?= htmlspecialchars(__('Донор'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> —</option>
					</select>
					<select id="parserkit-fill-template" class="form-control" style="min-width:220px;">
						<option value="">— <?= htmlspecialchars(__('Шаблон'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> —</option>
					</select>
					<button type="button" class="btn btn-default" id="parserkit-fill-list"><?= htmlspecialchars(__('Список записей'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></button>
				</div>
				<select id="parserkit-fill-record" class="form-control" style="min-width:100%;margin-bottom:8px;" size="6"></select>
				<button type="button" class="btn btn-primary" id="parserkit-fill-apply"><?= htmlspecialchars(__('Заполнить поля'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></button>
				<span id="parserkit-fill-status" class="text-muted" style="margin-left:8px;"></span>
			</div>
		</div>
	</div>
	<script>
	(function () {
		var panel = document.getElementById('parserkit-news-panel');
		if (!panel || panel.getAttribute('data-pk-bound')) return;
		panel.setAttribute('data-pk-bound', '1');

		var ajaxBase = panel.getAttribute('data-pk-ajax') || '/devcraft/ajax.php';
		var eventName = panel.getAttribute('data-pk-event') || 'addnews';
		var donorSel = document.getElementById('parserkit-fill-donor');
		var tplSel = document.getElementById('parserkit-fill-template');
		var recSel = document.getElementById('parserkit-fill-record');
		var status = document.getElementById('parserkit-fill-status');

		function userHash() {
			if (typeof window.dle_login_hash === 'string' && window.dle_login_hash) return window.dle_login_hash;
			var inp = document.querySelector('input[name="user_hash"]');
			return inp && inp.value ? inp.value : '';
		}

		function post(method, data) {
			// Админская форма новости: admin + явный mod=parserkit (не зависит от body.dataset.mod)
			var url = ajaxBase + (ajaxBase.indexOf('?') >= 0 ? '&' : '?') +
				'mod=parserkit&controller=admin&method=' + encodeURIComponent(method);
			return fetch(url, {
				method: 'POST',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: new URLSearchParams({
					user_hash: userHash(),
					data: JSON.stringify(data || {})
				}).toString()
			}).then(function (r) { return r.json(); }).then(function (payload) {
				if (payload && payload.success === false) {
					var msg = (payload.error && payload.error.message) || 'Ошибка';
					// Нет прав на секцию модуля — пробуем public (сессия участника сайта)
					if (payload.error && payload.error.code === 'forbidden') {
						return postPublic(method, data);
					}
					throw new Error(msg);
				}
				return payload;
			});
		}

		function postPublic(method, data) {
			var url = ajaxBase + (ajaxBase.indexOf('?') >= 0 ? '&' : '?') +
				'mod=parserkit&controller=public&method=' + encodeURIComponent(method);
			return fetch(url, {
				method: 'POST',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: new URLSearchParams({
					user_hash: userHash(),
					data: JSON.stringify(data || {})
				}).toString()
			}).then(function (r) { return r.json(); }).then(function (payload) {
				if (payload && payload.success === false) {
					throw new Error((payload.error && payload.error.message) || 'Ошибка');
				}
				return payload;
			});
		}

		function newsContext() {
			return {
				event: eventName,
				category: (document.querySelector('[name="category[]"]') || document.querySelector('[name="category"]') || {}).value || '',
				xfields: '',
				fields: {
					title: (document.querySelector('#title') || {}).value || '',
					short_story: (document.querySelector('#short_story') || {}).value || '',
					full_story: (document.querySelector('#full_story') || {}).value || ''
				}
			};
		}

		function setFieldValue(name, value) {
			var el = document.querySelector('#' + name) || document.querySelector('[name="' + name + '"]');
			if (!el) return;
			el.value = value;
			if (typeof tinymce !== 'undefined' && tinymce.get(name)) {
				tinymce.get(name).setContent(value);
			}
		}

		post('fill_donors', {}).then(function (res) {
			var items = (res && res.data && res.data.items) || [];
			items.forEach(function (it) {
				var o = document.createElement('option');
				o.value = it.id;
				o.textContent = it.name;
				donorSel.appendChild(o);
			});
		}).catch(function (e) {
			status.textContent = e.message || 'Ошибка загрузки доноров';
		});

		donorSel.addEventListener('change', function () {
			tplSel.innerHTML = '<option value="">— Шаблон —</option>';
			recSel.innerHTML = '';
			if (!donorSel.value) return;
			post('fill_templates', {
				donor_id: donorSel.value,
				news_context: newsContext()
			}).then(function (res) {
				var data = (res && res.data) || {};
				(data.items || []).forEach(function (it) {
					var o = document.createElement('option');
					o.value = it.id;
					o.textContent = it.name;
					if (data.auto_id && String(data.auto_id) === String(it.id)) o.selected = true;
					tplSel.appendChild(o);
				});
			}).catch(function (e) {
				status.textContent = e.message || 'Ошибка шаблонов';
			});
		});

		document.getElementById('parserkit-fill-list').addEventListener('click', function () {
			if (!donorSel.value || !tplSel.value) {
				status.textContent = 'Выберите донора и шаблон';
				return;
			}
			status.textContent = 'Загрузка…';
			post('fill_list', {
				donor_id: donorSel.value,
				template_id: tplSel.value
			}).then(function (res) {
				recSel.innerHTML = '';
				var records = (res && res.data && res.data.records) || [];
				if (!records.length) {
					status.textContent = 'Записей нет';
					return;
				}
				records.forEach(function (r) {
					var o = document.createElement('option');
					o.value = r.key;
					o.textContent = r.title || r.key;
					recSel.appendChild(o);
				});
				status.textContent = records.length + ' записей';
			}).catch(function (e) {
				status.textContent = e.message || 'Ошибка списка';
			});
		});

		document.getElementById('parserkit-fill-apply').addEventListener('click', function () {
			if (!donorSel.value || !tplSel.value || !recSel.value) {
				status.textContent = 'Выберите запись';
				return;
			}
			var snapshot = newsContext().fields;
			function apply(confirmOverwrite) {
				return post('fill_apply', {
					donor_id: donorSel.value,
					template_id: tplSel.value,
					key: recSel.value,
					form_snapshot: snapshot,
					news_context: newsContext(),
					confirm_overwrite: confirmOverwrite ? 1 : 0
				}).then(function (res) {
					var data = (res && res.data) || {};
					if (data.needs_overwrite_confirm) {
						if (window.confirm('Перезаписать уже заполненные поля?')) {
							return apply(true);
						}
						status.textContent = 'Отменено';
						return;
					}
					var draft = data.draft || {};
					Object.keys(draft).forEach(function (k) {
						setFieldValue(k, draft[k]);
					});
					var warnings = data.warnings || [];
					status.textContent = warnings.length ? ('Готово, предупреждения: ' + warnings.join('; ')) : 'Готово';
				});
			}
			apply(false).catch(function (e) {
				status.textContent = e.message || 'Ошибка заполнения';
			});
		});
	})();
	</script>
	<?php

	return (string) ob_get_clean();
}
