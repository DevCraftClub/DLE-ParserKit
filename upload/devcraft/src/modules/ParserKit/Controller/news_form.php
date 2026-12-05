<?php

/**
 * Вставка панели ParserKit на форму add/edit news (админка).
 *
 * include через install.xml → engine/inc/addnews.php / editnews.php.
 */
if (!defined('DATALIFEENGINE') || !defined('LOGGED_IN')) {
	die('Hacking attempt!');
}

/**
 * HTML-блок заполнения из донора на форме новости + скрипт вызова public Ajax.
 */
function parserkitNewsFormHtml(string $context = 'admin'): string {
	$event = $context === 'editnews' ? 'editnews' : 'addnews';
	// Режим fill_* привязан к nonce формы (несколько вкладок add/edit не затирают друг друга).
	$gate  = bin2hex(random_bytes(16));
	$gates = $_SESSION['parserkit_fill_gates'] ?? [];

	if (!is_array($gates)) {
		$gates = [];
	}

	global $member_id;
	$userId       = (int) ($member_id['user_id'] ?? 0);
	$gates[$gate] = [
		'event'   => $event,
		'user_id' => $userId,
		'exp'     => time() + 86400,
	];

	if (count($gates) > 32) {
		$gates = array_slice($gates, -32, NULL, TRUE);
	}

	$_SESSION['parserkit_fill_gates'] = $gates;
	unset($_SESSION['parserkit_fill_event']);
	$ajaxBase = '/devcraft/ajax.php';
	$homeUrl  = '';

	if (!empty($GLOBALS['config']['http_home_url'])) {
		$homeUrl  = rtrim((string) $GLOBALS['config']['http_home_url'], '/');
		$ajaxBase = $homeUrl . '/devcraft/ajax.php';
	}

	$debugJs = ($homeUrl !== '' ? $homeUrl : '') . '/devcraft/src/templates/core/assets/js/debug.js';

	if (class_exists(\DevCraft\Modules\Admin\DebugToolbar\ToolbarService::class)) {
		try {
			$debugJs = \DevCraft\Modules\Admin\DebugToolbar\ToolbarService::debugJsUrl();
		} catch (\Throwable) {
			// оставляем запасной путь выше
		}
	}

	ob_start();
	?>
	<div class="form-group parserkit-news-panel" id="parserkit-news-panel"
	     data-pk-event="<?= htmlspecialchars($event, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?>"
	     data-pk-gate="<?= htmlspecialchars($gate, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?>"
	     data-pk-ajax="<?= htmlspecialchars($ajaxBase, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?>"
	     data-pk-debug-js="<?= htmlspecialchars($debugJs, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?>">
		<label class="control-label col-sm-2">ParserKit</label>
		<div class="col-sm-10">
			<div class="well well-sm" style="position:relative;">
				<span id="parserkit-fill-loader" hidden
				      style="position:absolute;top:8px;right:8px;width:16px;height:16px;border:2px solid #ccc;border-top-color:#333;border-radius:50%;animation:parserkit-spin .7s linear infinite;"></span>
				<style>@keyframes parserkit-spin {
                         to {transform: rotate(360deg)}
                       }
                  #parserkit-fill-loader[hidden] {display: none !important}</style>
				<div class="form-inline" style="margin-bottom:8px;">
					<select id="parserkit-fill-donor" class="form-control" style="min-width:220px;">
						<option value="">— <?= htmlspecialchars(__('Донор'), ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?> —</option>
					</select>
					<select id="parserkit-fill-template" class="form-control" style="min-width:220px;">
						<option value="">— <?= htmlspecialchars(__('Шаблон'), ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?> —</option>
					</select>
					<select id="parserkit-fill-schema" class="form-control" style="min-width:180px;" hidden>
						<option value="query"><?= htmlspecialchars(__('Список'), ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?></option>
					</select>
					<button type="button" class="btn btn-default" id="parserkit-fill-list"><?= htmlspecialchars(__('Начать поиск'),
							ENT_QUOTES|ENT_SUBSTITUTE,
							'UTF-8') ?></button>
				</div>
				<select id="parserkit-fill-record" class="form-control" style="min-width:100%;margin-bottom:8px;">
					<option value="">— <?= htmlspecialchars(__('Запись'), ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?> —</option>
				</select>
				<button type="button" class="btn btn-primary" id="parserkit-fill-apply"><?= htmlspecialchars(__('Заполнить поля'),
						ENT_QUOTES|ENT_SUBSTITUTE,
						'UTF-8') ?></button>
				<button type="button" class="btn btn-default" id="parserkit-fill-all" hidden disabled><?= htmlspecialchars(__('Все записи'),
						ENT_QUOTES|ENT_SUBSTITUTE,
						'UTF-8') ?></button>
				<span id="parserkit-fill-status" class="text-muted" style="margin-left:8px;"></span>
				<details id="parserkit-fill-report" hidden>
					<summary><span><?= htmlspecialchars(__('Итог заполнения'), ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8') ?></span></summary>
					<div id="parserkit-fill-bulk" hidden style="margin:8px 0;">
						<button type="button" class="btn btn-default btn-sm" id="parserkit-fill-replace-all"><?= htmlspecialchars(__('Заменить все'),
								ENT_QUOTES|ENT_SUBSTITUTE,
								'UTF-8') ?></button>
						<button type="button" class="btn btn-default btn-sm" id="parserkit-fill-keep-all"><?= htmlspecialchars(__('Оставить все'),
								ENT_QUOTES|ENT_SUBSTITUTE,
								'UTF-8') ?></button>
					</div>
					<div id="parserkit-fill-rows"></div>
				</details>
				<style>
                  #parserkit-fill-report {margin-top: 8px}
                  #parserkit-fill-report[hidden] {display: none !important}
                  #parserkit-fill-report summary {cursor: pointer;list-style: none}
                  #parserkit-fill-report summary::-webkit-details-marker {display: none}
                  #parserkit-fill-report summary::marker {content: ""}
                  #parserkit-fill-report summary::before {content: "▼";display: inline-block;margin-right: 6px}
                  #parserkit-fill-report[open] summary::before {content: "▲"}
                  #parserkit-fill-report summary span {text-decoration: underline}
                  .pk-fill-row {display: flex;gap: 8px;justify-content: space-between;align-items: flex-start;padding: 6px 0;border-bottom: 1px solid #eee}
                  .pk-fill-row.is-error {background: #fde8e8;color: #8a1f1f}
                  .pk-fill-note {font-size: 12px;color: #666}
                  .pk-fill-row.is-error .pk-fill-note {color: #8a1f1f}
                  .pk-fill-actions {display: flex;gap: 4px;flex-shrink: 0}
                  @media (max-width: 700px) {
                    .pk-fill-row {flex-direction: column}
                  }
				</style>
			</div>
		</div>
	</div>
	<script>
      (function () {
        var panel = document.getElementById('parserkit-news-panel');
        if (!panel || panel.getAttribute('data-pk-bound')) {
          return;
        }
        panel.setAttribute('data-pk-bound', '1');

        var ajaxBase = panel.getAttribute('data-pk-ajax') || '/devcraft/ajax.php';
        var eventName = panel.getAttribute('data-pk-event') || 'addnews';
        var fillGate = panel.getAttribute('data-pk-gate') || '';
        var donorSel = document.getElementById('parserkit-fill-donor');
        var tplSel = document.getElementById('parserkit-fill-template');
        var schemaSel = document.getElementById('parserkit-fill-schema');
        var recSel = document.getElementById('parserkit-fill-record');
        var pendingChainKey = '';
        var status = document.getElementById('parserkit-fill-status');
        var loader = document.getElementById('parserkit-fill-loader');
        var busy = 0;

        function setBusy(on) {
          busy += on ? 1 : -1;
          if (busy < 0) {
            busy = 0;
          }
          if (loader) {
            loader.hidden = busy === 0;
          }
        }

        function resetRecords() {
          recSel.innerHTML = '<option value="">— Запись —</option>';
          syncAllButton();
        }

        function donorAllowsAll() {
          var opt = donorSel.options[donorSel.selectedIndex];
          var prefix = schemaSel ? schemaSel.value : 'query';
          return prefix === 'query' && !!(opt && opt.getAttribute('data-allow-all') === '1');
        }

        function syncAllButton() {
          var btn = document.getElementById('parserkit-fill-all');
          if (!btn) {
            return;
          }
          if (!donorAllowsAll()) {
            btn.hidden = true;
            btn.disabled = true;
            return;
          }
          btn.hidden = false;
          var has = false;
          Array.prototype.forEach.call(recSel.options, function (opt) {
            if (opt.value) {
              has = true;
            }
          });
          btn.disabled = !has;
        }

        function userHash() {
          if (typeof window.dle_login_hash === 'string' && window.dle_login_hash) {
            return window.dle_login_hash;
          }
          var inp = document.querySelector('input[name="user_hash"]');
          return inp && inp.value ? inp.value : '';
        }

        function withGate(data) {
          var payload = data || {};
          if (fillGate) {
            payload.fill_gate = fillGate;
          }
          return payload;
        }

        var debugJsUrl = (panel.getAttribute('data-pk-debug-js') || '').trim();
        var debugJsWait = null;

        function consumeDcDebug(payload) {
          if (window.DevCraft && DevCraft.Debug && typeof DevCraft.Debug.consumeAjax === 'function') {
            DevCraft.Debug.consumeAjax(payload);
            return true;
          }
          if (window.DevCraftDebug && typeof DevCraftDebug.consume === 'function') {
            DevCraftDebug.consume(payload);
            return true;
          }
          return false;
        }

        /** Запасной вывод, если debug.js ещё не на странице. */
        function fallbackDcDebug(payload) {
          var bag = payload && payload._dc_debug;
          if (!bag || typeof bag !== 'object') {
            return;
          }
          var label = bag.label || 'ParserKit AJAX';
          console.groupCollapsed(label);
          if (bag.pipeline_ms) {
            console.log('pipeline_ms', bag.pipeline_ms);
          }
          if (bag.request_ms != null) {
            console.log('request_ms', bag.request_ms);
          }
          if (bag.sql_ms != null) {
            console.log('sql_ms', bag.sql_ms);
          }
          if (bag.total_count != null) {
            console.log('sql_count', bag.total_count);
          }
          if (bag.sections) {
            console.log('sections', bag.sections);
          }
          console.groupEnd();
        }

        function hasDcDebugApi() {
          return !!(window.DevCraftDebug && typeof DevCraftDebug.consume === 'function')
            || !!(window.DevCraft && DevCraft.Debug && typeof DevCraft.Debug.consumeAjax === 'function');
        }

        function ensureDebugJs() {
          if (hasDcDebugApi()) {
            return Promise.resolve();
          }
          if (!debugJsUrl) {
            return Promise.resolve();
          }
          if (document.querySelector('script[data-dc-debug-js]')) {
            return debugJsWait || Promise.resolve();
          }
          if (debugJsWait) {
            return debugJsWait;
          }
          debugJsWait = new Promise(function (resolve) {
            var s = document.createElement('script');
            s.src = debugJsUrl;
            s.async = true;
            s.setAttribute('data-dc-debug-js', '1');
            s.onload = function () { resolve(); };
            s.onerror = function () { resolve(); };
            document.head.appendChild(s);
          });
          return debugJsWait;
        }

        /** Печать `_dc_debug` (debug.js с панели или подгрузка / запасной вывод). */
        function emitDcDebug(payload) {
          if (!payload || !payload._dc_debug) {
            return;
          }
          if (consumeDcDebug(payload)) {
            return;
          }
          ensureDebugJs().then(function () {
            if (!consumeDcDebug(payload)) {
              fallbackDcDebug(payload);
            }
          });
        }

        function post(method, data) {
          // Админская форма новости: admin + явный mod=parserkit (не зависит от body.dataset.mod)
          setBusy(true);
          var url = ajaxBase + (ajaxBase.indexOf('?') >= 0 ? '&' : '?') +
            'mod=parserkit&controller=admin&method=' + encodeURIComponent(method);
          return fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({
              user_hash: userHash(),
              data: JSON.stringify(withGate(data)),
            }).toString(),
          }).then(function (r) { return r.json(); }).then(function (payload) {
            emitDcDebug(payload);
            if (payload && payload.success === false) {
              var msg = (payload.error && payload.error.message) || 'Ошибка';
              // Нет прав на секцию модуля — пробуем public (сессия участника сайта)
              if (payload.error && payload.error.code === 'forbidden') {
                return postPublic(method, data);
              }
              throw new Error(msg);
            }
            return payload;
          }).finally(function () {
            setBusy(false);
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
              data: JSON.stringify(withGate(data)),
            }).toString(),
          }).then(function (r) { return r.json(); }).then(function (payload) {
            emitDcDebug(payload);
            if (payload && payload.success === false) {
              throw new Error((payload.error && payload.error.message) || 'Ошибка');
            }
            return payload;
          });
        }

        function plainFieldText(html) {
          var doc = new DOMParser().parseFromString(String(html || ''), 'text/html');
          return String(doc.body.textContent || '').replace(/\s+/g, ' ').trim();
        }

        function searchFromDonor() {
          var opt = donorSel.options[donorSel.selectedIndex];
          var source = (opt && opt.getAttribute('data-search-source')) || 'title';
          var text = readControl(fieldElement(source));
          if (source === 'short_story' || source === 'full_story') {
            text = plainFieldText(text);
          }
          return String(text || '').trim();
        }

        function searchFieldLabel() {
          var opt = donorSel.options[donorSel.selectedIndex];
          return (opt && opt.getAttribute('data-search-label')) || 'Заголовок';
        }

        function donorNeedsSearch() {
          var opt = donorSel.options[donorSel.selectedIndex];
          return !!(opt && opt.getAttribute('data-needs-search') === '1');
        }

        function loadRecords() {
          if (!donorSel.value || !tplSel.value) {
            status.textContent = 'Выберите донора и шаблон';
            return;
          }
          var prefix = schemaSel ? schemaSel.value : 'query';
          var chainedFrom = schemaSel ? (schemaSel.options[schemaSel.selectedIndex] || {}).getAttribute('data-search-schema-prefix') : '';
          var search = searchFromDonor();
          if (chainedFrom) {
            search = pendingChainKey || recSel.value || '';
            if (!search) {
              resetRecords();
              status.textContent = 'Сначала выберите запись схемы «' + chainedFrom + '»';
              return;
            }
          } else if (donorNeedsSearch() && !search) {
            resetRecords();
            status.textContent = 'Заполните поле «' + searchFieldLabel() + '»';
            return;
          }
          status.className = 'text-muted';
          status.textContent = 'Загрузка…';
          post('fill_list', {
            donor_id: donorSel.value,
            template_id: tplSel.value,
            schema_prefix: prefix,
            search: search,
            form_fields: formFields(),
          }).then(function (res) {
            resetRecords();
            var records = (res && res.data && res.data.records) || [];
            if (!records.length) {
              status.textContent = 'Записей нет';
              return;
            }
            pendingChainKey = '';
            records.forEach(function (r) {
              var o = document.createElement('option');
              o.value = r.key;
              o.textContent = Object.prototype.hasOwnProperty.call(r, 'title') ? r.title : r.key;
              recSel.appendChild(o);
            });
            status.textContent = records.length + ' записей';
            syncAllButton();
          }).catch(function (e) {
            status.className = 'fg-red';
            status.textContent = e.message || 'Ошибка списка';
          });
        }

        function readControl(el) {
          if (!el) {
            return '';
          }
          if (typeof tinymce !== 'undefined' && el.id && tinymce.get(el.id)) {
            return tinymce.get(el.id).getContent() || '';
          }
          if (el.type === 'checkbox') {
            return el.checked ? '1' : '';
          }
          if (el.tagName === 'SELECT') {
            var picked = [];
            Array.prototype.forEach.call(el.options, function (opt) {
              if (opt.selected && opt.value !== '') {
                picked.push(opt.value);
              }
            });
            return picked.join(',');
          }
          return el.value || '';
        }

        function formFields() {
          var fields = {};
          ['title', 'short_story', 'full_story', 'tags', 'keywords', 'descr', 'alt_name'].forEach(function (id) {
            var el = fieldElement(id);
            if (el) {
              fields[id] = readControl(el);
            }
          });
          var cat = document.getElementById('category') || document.querySelector('[name="category[]"]') || document.querySelector('[name="category"]');
          if (cat) {
            fields.category = readControl(cat);
          }
          var seen = {};
          document.querySelectorAll('[id^="xf_"]').forEach(function (el) {
            var name = el.id.slice(3);
            if (!name || seen[name]) {
              return;
            }
            seen[name] = true;
            fields['xfields.' + name] = readControl(el);
          });
          return fields;
        }

        function newsContext() {
          var fields = formFields();
          return {
            event: eventName,
            category: fields.category || '',
            xfields: '',
            fields: fields,
          };
        }

        function setFieldValue(name, value) {
          var el = fieldElement(name);
          if (!el) {
            return;
          }
          writeFieldValue(el, value);
        }

        function fieldElement(name) {
          if (name === 'category') {
            return document.getElementById('category')
              || document.querySelector('[name="category[]"]')
              || document.querySelector('[name="category"]');
          }
          if (name.indexOf('xfields.') === 0) {
            var xf = name.slice(8);
            return document.getElementById('xf_' + xf)
              || document.querySelector('[name="xfield[' + xf + ']"]')
              || document.querySelector('[name="xfield[' + xf + '][]"]');
          }
          return document.getElementById(name) || document.querySelector('[name="' + name + '"]');
        }

        function writeFieldValue(el, value) {
          var text = value == null ? '' : String(value);
          if (el.type === 'checkbox') {
            el.checked = text === '1' || text === 'yes' || text === 'on' || text === 'true';
            if (window.jQuery) {
              jQuery(el).trigger('change');
            }
            return;
          }
          if (el.tagName === 'SELECT') {
            var parts = text.split(',');
            var i;
            for (i = 0; i < parts.length; i++) {
              parts[i] = parts[i].replace(/^\s+|\s+$/g, '');
            }
            Array.prototype.forEach.call(el.options, function (opt) {
              opt.selected = parts.indexOf(opt.value) !== -1 || parts.indexOf(opt.text) !== -1;
            });
            if (window.jQuery) {
              var $el = jQuery(el);
              $el.trigger('change');
              try {
                if ($el.data('chosen')) {
                  $el.trigger('chosen:updated');
                }
                if ($el.data('selectpicker')) {
                  $el.selectpicker('refresh');
                }
              } catch (e) {}
            }
            return;
          }
          el.value = text;
          if (typeof tinymce !== 'undefined' && el.id && tinymce.get(el.id)) {
            tinymce.get(el.id).setContent(text);
          }
          paintLinkedField(el, text);
          paintStoredFile(el, text);
        }

        function paintLinkedField(el, text) {
          if (!window.jQuery) {
            return;
          }
          if (el.getAttribute('data-rel') !== 'links' && el.id !== 'tags') {
            return;
          }
          try {
            jQuery(el).tokenfield('setTokens', text);
          } catch (e) {}
        }

        function paintStoredFile(el, text) {
          if (!el.id || el.id.indexOf('xf_') !== 0) {
            return;
          }
          var box = document.getElementById('uploadedfile_' + el.id.slice(3));
          if (!box || !text) {
            return;
          }
          var parts = text.split(',');
          var html = '';
          var i;
          for (i = 0; i < parts.length; i++) {
            var path = parts[i].split('|')[0].replace(/^\s+|\s+$/g, '');
            if (!path) {
              continue;
            }
            var src = path.indexOf('http://') === 0 || path.indexOf('https://') === 0
              ? path
              : ('/' + path.replace(/^\/+/, ''));
            html += '<div class="file-preview-card uploadedfile"><div class="file-content"><img src="' + src.replace(/"/g, '&quot;') + '" class="file-preview-image" alt=""></div></div>';
          }
          if (!html) {
            return;
          }
          box.innerHTML = html;
          var xf = el.id.slice(3);
          var btn = document.getElementById('upload_button_' + xf);
          if (btn) {
            btn.setAttribute('disabled', 'disabled');
          }
          if (window.file_uploaders && window.file_uploaders[xf] && window.file_uploaders[xf].disableBrowse) {
            try { window.file_uploaders[xf].disableBrowse(true); } catch (e) {}
          }
        }

        post('fill_donors', {}).then(function (res) {
          var items = (res && res.data && res.data.items) || [];
          items.forEach(function (it) {
            var o = document.createElement('option');
            o.value = it.id;
            o.textContent = it.name;
            if (it.needs_search) {
              o.setAttribute('data-needs-search', '1');
            }
            if (it.allow_all_records) {
              o.setAttribute('data-allow-all', '1');
            }
            o.setAttribute('data-search-source', it.search_source || 'title');
            o.setAttribute('data-search-label', it.search_label || 'Заголовок');
            donorSel.appendChild(o);

            if (schemaSel && Array.isArray(it.schemas) && it.schemas.length) {
              it.schemas.forEach(function (s) {
                if (s.prefix === 'query') {
                  return;
                }
                var so = document.createElement('option');
                so.value = s.prefix;
                so.textContent = s.title || s.prefix;
                so.setAttribute('data-prefix', s.prefix);
                if (s.search_schema_prefix) {
                  so.setAttribute('data-search-schema-prefix', s.search_schema_prefix);
                }
                schemaSel.appendChild(so);
              });
              if (it.schemas.length > 1) {
                schemaSel.hidden = false;
              }
            }
          });
        }).catch(function (e) {
          status.className = 'fg-red';
          status.textContent = e.message || 'Ошибка загрузки доноров';
        });

        var templateReloadTimer = null;

        function applyTemplateOptions(res, keepSelection) {
          var prev = keepSelection ? tplSel.value : '';
          tplSel.innerHTML = '<option value="">— Шаблон —</option>';
          var data = (res && res.data) || {};
          (data.items || []).forEach(function (it) {
            var o = document.createElement('option');
            o.value = it.id;
            o.textContent = it.name;
            if (data.auto_id && String(data.auto_id) === String(it.id)) {
              o.selected = true;
            }
            tplSel.appendChild(o);
          });
          if (keepSelection && prev) {
            var found = false;
            Array.prototype.forEach.call(tplSel.options, function (opt) {
              if (String(opt.value) === String(prev)) {
                opt.selected = true;
                found = true;
              }
            });
            if (!found) {
              resetRecords();
            }
            return;
          }
          if (tplSel.value) {
            loadRecords();
          } else {
            resetRecords();
          }
        }

        function loadTemplates(opts) {
          opts = opts || {};
          var keepSelection = !!opts.keepSelection;
          if (!donorSel.value) {
            tplSel.innerHTML = '<option value="">— Шаблон —</option>';
            resetRecords();
            return;
          }
          post('fill_templates', {
            donor_id: donorSel.value,
            news_context: newsContext(),
          }).then(function (res) {
            applyTemplateOptions(res, keepSelection);
          }).catch(function (e) {
            status.className = 'fg-red';
            status.textContent = e.message || 'Ошибка шаблонов';
          });
        }

        function scheduleTemplateReload() {
          if (!donorSel.value) {
            return;
          }
          if (templateReloadTimer) {
            clearTimeout(templateReloadTimer);
          }
          templateReloadTimer = setTimeout(function () {
            templateReloadTimer = null;
            loadTemplates({ keepSelection: true });
          }, 300);
        }

        function bindTemplateFieldWatchers() {
          var titleEl = fieldElement('title');
          if (titleEl && !titleEl.getAttribute('data-pk-tpl-watch')) {
            titleEl.setAttribute('data-pk-tpl-watch', '1');
            titleEl.addEventListener('input', scheduleTemplateReload);
            titleEl.addEventListener('change', scheduleTemplateReload);
          }
          var cat = document.getElementById('category')
            || document.querySelector('[name="category[]"]')
            || document.querySelector('[name="category"]');
          if (cat && !cat.getAttribute('data-pk-tpl-watch')) {
            cat.setAttribute('data-pk-tpl-watch', '1');
            cat.addEventListener('change', scheduleTemplateReload);
          }
          document.querySelectorAll('[id^="xf_"]').forEach(function (el) {
            if (el.getAttribute('data-pk-tpl-watch')) {
              return;
            }
            el.setAttribute('data-pk-tpl-watch', '1');
            el.addEventListener('input', scheduleTemplateReload);
            el.addEventListener('change', scheduleTemplateReload);
          });
        }

        donorSel.addEventListener('change', function () {
          tplSel.innerHTML = '<option value="">— Шаблон —</option>';
          if (schemaSel) {
            schemaSel.innerHTML = '<option value="query">Список</option>';
          }
          resetRecords();
          if (!donorSel.value) {
            return;
          }
          loadTemplates({ keepSelection: false });
        });

        if (schemaSel) {
          schemaSel.addEventListener('change', function () {
            var opt = schemaSel.options[schemaSel.selectedIndex];
            var chainedFrom = opt ? opt.getAttribute('data-search-schema-prefix') : '';
            pendingChainKey = (chainedFrom && recSel.value) ? recSel.value : '';
            resetRecords();
            if (tplSel.value) {
              loadRecords();
            }
          });
        }

        bindTemplateFieldWatchers();

        tplSel.addEventListener('change', function () {
          resetRecords();
          if (!tplSel.value) {
            return;
          }
          loadRecords();
        });

        document.getElementById('parserkit-fill-list').addEventListener('click', loadRecords);

        var fillRows = [];
        var fileQueue = [];
        var fileActive = 0;
        var fillStatusLabel = {
          written: 'Записано',
          conflict: 'В форме другое значение',
          empty: 'Разбор дал пусто',
          pending: 'Загружается…',
          error: 'Ошибка',
          kept: 'Оставлено',
        };
        var fillStatusOrder = { conflict: 0, pending: 1, error: 2, empty: 3, written: 4, kept: 5 };

        function paintFillReport() {
          var box = document.getElementById('parserkit-fill-report');
          var host = document.getElementById('parserkit-fill-rows');
          var bulk = document.getElementById('parserkit-fill-bulk');
          if (!box || !host) {
            return;
          }
          box.hidden = false;
          var list = fillRows.slice().sort(function (a, b) {
            return (fillStatusOrder[a.status] || 9) - (fillStatusOrder[b.status] || 9);
          });
          host.innerHTML = '';
          var conflicts = 0;
          list.forEach(function (row) {
            if (row.status === 'conflict') {
              conflicts += 1;
            }
            host.appendChild(fillRowEl(row));
          });
          if (bulk) {
            bulk.hidden = conflicts === 0;
          }
        }

        function fillRowEl(row) {
          var div = document.createElement('div');
          div.className = 'pk-fill-row' + (row.status === 'error' ? ' is-error' : '');
          var main = document.createElement('div');
          var title = document.createElement('strong');
          title.textContent = row.label || row.target;
          if (row.target) {
            title.setAttribute('data-parse-info', row.target);
          }
          var note = document.createElement('div');
          note.className = 'pk-fill-note';
          note.textContent = fillStatusLabel[row.status] || row.status;
          if (row.detail && row.status !== 'error') {
            note.textContent += ' — ' + row.detail;
          }
          main.appendChild(title);
          main.appendChild(note);
          div.appendChild(main);
          if (row.status === 'error' && row.detail) {
            div.style.cursor = 'pointer';
            div.title = 'Показать ошибку';
            div.addEventListener('click', function () {
              showFillErrorDialog(row);
            });
          }
          if (row.status === 'conflict') {
            var actions = document.createElement('div');
            actions.className = 'pk-fill-actions';
            actions.appendChild(fillBtn('Заменить', function () { replaceFillRow(row); }));
            actions.appendChild(fillBtn('Оставить', function () { keepFillRow(row); }));
            div.appendChild(actions);
          }
          return div;
        }

        function showFillErrorDialog(row) {
          var text = (row.label || row.target || '') + '\n\n' + (row.detail || '');
          if (typeof DLEconfirm === 'function') {
            DLEconfirm(text, 'Ошибка заполнения');
            return;
          }
          if (typeof dile_alert === 'function') {
            dile_alert(text);
            return;
          }
          window.alert(text);
        }

        function fillBtn(text, onClick) {
          var button = document.createElement('button');
          button.type = 'button';
          button.className = 'btn btn-default btn-sm';
          button.textContent = text;
          button.addEventListener('click', onClick);
          return button;
        }

        function replaceFillRow(row) {
          if (row.file) {
            row.status = 'pending';
            row.detail = '';
            paintFillReport();
            enqueueFillFile(row);
            return;
          }
          setFieldValue(row.target, row.proposed || '');
          row.status = 'written';
          row.detail = '';
          paintFillReport();
        }

        function keepFillRow(row) {
          row.status = 'kept';
          paintFillReport();
        }

        function replaceAllFill() {
          fillRows.forEach(function (row) {
            if (row.status !== 'conflict') {
              return;
            }
            if (row.file) {
              row.status = 'pending';
              row.detail = '';
              enqueueFillFile(row);
              return;
            }
            setFieldValue(row.target, row.proposed || '');
            row.status = 'written';
          });
          paintFillReport();
        }

        function keepAllFill() {
          fillRows.forEach(function (row) {
            if (row.status === 'conflict') {
              row.status = 'kept';
            }
          });
          paintFillReport();
        }

        function enqueueFillFile(row) {
          fileQueue.push(row);
          pumpFillFiles();
        }

        function startFillFile(row) {
          fileActive += 1;
          post('fill_store_file', {
            target: row.target,
            value: row.proposed || '',
            news_context: newsContext(),
          }).then(function (res) {
            var data = (res && res.data) || {};
            setFieldValue(row.target, data.value || '');
            if (data.error) {
              row.status = 'error';
              row.detail = data.error;
              row.proposed = data.value || row.proposed || '';
            } else {
              row.status = 'written';
              row.detail = '';
            }
          }).catch(function (e) {
            row.status = 'error';
            row.detail = (e && e.message) || 'Файл не сохранён';
          }).finally(function () {
            fileActive -= 1;
            paintFillReport();
            pumpFillFiles();
          });
        }

        function pumpFillFiles() {
          while (fileActive < 1 && fileQueue.length) {
            startFillFile(fileQueue.shift());
          }
        }

        var replaceAllBtn = document.getElementById('parserkit-fill-replace-all');
        var keepAllBtn = document.getElementById('parserkit-fill-keep-all');
        if (replaceAllBtn) {
          replaceAllBtn.addEventListener('click', replaceAllFill);
        }
        if (keepAllBtn) {
          keepAllBtn.addEventListener('click', keepAllFill);
        }

        document.getElementById('parserkit-fill-apply').addEventListener('click', function () {
          if (!donorSel.value || !tplSel.value || !recSel.value) {
            status.textContent = 'Выберите запись';
            return;
          }
          var prefix = schemaSel ? schemaSel.value : 'query';
          var chainedFrom = schemaSel ? (schemaSel.options[schemaSel.selectedIndex] || {}).getAttribute('data-search-schema-prefix') : '';
          var search = chainedFrom ? recSel.value : searchFromDonor();
          applyFill({
            donor_id: donorSel.value,
            template_id: tplSel.value,
            schema_prefix: prefix,
            key: recSel.value,
            search: search,
            form_snapshot: formFields(),
            form_fields: formFields(),
            news_context: newsContext(),
          });
        });

        var allBtn = document.getElementById('parserkit-fill-all');
        if (allBtn) {
          allBtn.addEventListener('click', function () {
            if (!donorSel.value || !tplSel.value || !donorAllowsAll()) {
              return;
            }
            var snapshot = formFields();
            applyFill({
              donor_id: donorSel.value,
              template_id: tplSel.value,
              schema_prefix: 'query',
              scope: 'all',
              search: searchFromDonor(),
              form_snapshot: snapshot,
              form_fields: snapshot,
              news_context: newsContext(),
            });
          });
        }

        function applyFill(payload) {
          post('fill_apply', payload).then(function (res) {
            var data = (res && res.data) || {};
            var draft = data.draft || {};
            Object.keys(draft).forEach(function (k) {
              setFieldValue(k, draft[k]);
            });
            fillRows = data.rows || [];
            var report = document.getElementById('parserkit-fill-report');
            if (report) {
              report.open = true;
            }
            paintFillReport();
            fillRows.forEach(function (row) {
              if (row.status === 'pending') {
                enqueueFillFile(row);
              }
            });
            var failed = fillRows.some(function (row) { return row.status === 'error'; });
            status.textContent = failed ? 'Есть ошибки' : 'Готово';
          }).catch(function (e) {
            status.className = 'fg-red';
            status.textContent = e.message || 'Ошибка заполнения';
          });
        }
      })();
	</script>
	<?php

	return (string) ob_get_clean();
}
