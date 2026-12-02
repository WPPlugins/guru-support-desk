(function ($) {
    'use strict';

    const cfg = window.GuruSupportAdmin || {};
    const $content = $('#gs-content');
    const $notice = $('#gs-notice');
    let currentDeskUrl = window.location.href;
    let currentDeskState = history.state;
    let noticeTimer;

    function notice(message, ok) {
        $notice.removeClass('is-error is-success')
            .addClass(ok ? 'is-success' : 'is-error')
            .text(message)
            .prop('hidden', false);
        window.clearTimeout(noticeTimer);
        noticeTimer = window.setTimeout(function () {
            $notice.prop('hidden', true);
        }, 5000);
    }

    function setBusy($el, busy) {
        $el.prop('disabled', busy).toggleClass('is-busy', busy);
    }

    function inlineStatus($button, state, message) {
        let $status = $button.next('.gs-inline-status');

        if (!$status.length) {
            $status = $('<span class="gs-inline-status" role="status" aria-live="polite"></span>');
            $button.after($status);
        }

        $status.removeClass('is-busy is-success is-error').empty();

        if (state === 'busy') {
            $status.addClass('is-busy').append('<span class="spinner is-active" aria-hidden="true"></span>');
            return;
        }

        if (message) {
            $status.addClass(state === 'success' ? 'is-success' : 'is-error').text(message);
        }
    }

    let confirmCallback = null;
    let confirmOpener = null;

    function closeConfirmModal(runAction) {
        const $modal = $('#gs-confirm-modal');
        const callback = confirmCallback;

        confirmCallback = null;
        $modal.prop('hidden', true).attr('aria-hidden', 'true').removeClass('gs-unsaved-confirm');
        $('body').removeClass('gs-confirm-open');

        if (confirmOpener && document.contains(confirmOpener)) {
            confirmOpener.focus();
        }
        confirmOpener = null;

        if (runAction && callback) {
            callback();
        }
    }

    function confirmAction(message, label, destructive, callback, title, cancelLabel) {
        const $modal = $('#gs-confirm-modal');
        const $button = $modal.find('.gs-confirm-ok');
        const $cancel = $modal.find('.gs-confirm-cancel');

        if (!$modal.length) {
            callback();
            return;
        }

        confirmCallback = callback;
        confirmOpener = document.activeElement;
        const modalTitle = title || cfg.confirmTitle || 'Please Confirm';
        $modal.find('#gs-confirm-title').text(modalTitle);
        $modal.toggleClass('gs-unsaved-confirm', modalTitle === (cfg.unsavedTitle || 'Unsaved Changes'));
        $modal.find('#gs-confirm-message').text(message || '');
        $cancel.text(cancelLabel || 'Cancel');
        $button
            .text(label || 'Confirm')
            .removeClass('button-primary gs-button-danger')
            .addClass(destructive ? 'gs-button-danger' : 'button-primary')
            .prop('hidden', false)
            .prop('disabled', false);

        $modal.prop('hidden', false).attr('aria-hidden', 'false');
        $('body').addClass('gs-confirm-open');
        $button.trigger('focus');
    }

    $(document).on('click', '.gs-confirm-cancel', function () {
        closeConfirmModal(false);
    });

    $(document).on('click', '.gs-confirm-ok', function () {
        closeConfirmModal(true);
    });

    $(document).on('click', '#gs-confirm-modal', function (e) {
        if (e.target === this) {
            closeConfirmModal(false);
        }
    });

    $(document).on('keydown', function (e) {
        const $modal = $('#gs-confirm-modal');
        if (!$modal.length || $modal.prop('hidden')) {
            return;
        }

        if (e.key === 'Escape') {
            e.preventDefault();
            closeConfirmModal(false);
            return;
        }

        if (e.key === 'Tab') {
            const $focusable = $modal.find('button:visible');
            if (!$focusable.length) {
                return;
            }
            const first = $focusable.get(0);
            const last = $focusable.get($focusable.length - 1);

            if (e.shiftKey && document.activeElement === first) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        }
    });

    function ajax(action, data, files) {
        const frontendAgent = parseInt(cfg.frontendAgent || 0, 10) === 1;

        if (files) {
            const fd = data instanceof FormData ? data : new FormData();
            if (!(data instanceof FormData)) {
                Object.keys(data || {}).forEach(function (key) {
                    fd.append(key, data[key]);
                });
            }
            fd.append('action', action);
            fd.append('nonce', cfg.nonce);
            if (frontendAgent) {
                fd.append('frontend_agent', '1');
            }
            return $.ajax({
                url: cfg.ajaxUrl,
                method: 'POST',
                data: fd,
                processData: false,
                contentType: false
            });
        }

        const payload = $.extend({}, data || {}, {
            action: action,
            nonce: cfg.nonce
        });
        if (frontendAgent) {
            payload.frontend_agent = 1;
        }
        return $.post(cfg.ajaxUrl, payload);
    }

    let mailStatusTimer = null;
    let mailStatusDue = 0;
    let mailStatusRequest = null;
    let mailPolling = parseInt(cfg.mailPolling || 0, 10) === 1;
    let lastMailCheck = parseInt(cfg.lastMailCheck || 0, 10);
    let nextMailCheck = parseInt(cfg.nextMailCheck || 0, 10);
    let currentTime = parseInt(cfg.currentTime || 0, 10) * 1000;
    let currentTimeOffset = parseInt(cfg.currentTimeOffset || 0, 10) * 1000;
    let currentTimeStarted = Date.now();
    let autoRefreshShownAt = 0;
    let autoRefreshHideTimer = null;

    function showAutoRefreshModal() {
        const $modal = $('#gs-auto-refresh-modal');
        if (!$modal.length) {
            return;
        }

        window.clearTimeout(autoRefreshHideTimer);
        autoRefreshHideTimer = null;
        autoRefreshShownAt = Date.now();
        $modal.prop('hidden', false).attr('aria-hidden', 'false');
    }

    function hideAutoRefreshModal() {
        const $modal = $('#gs-auto-refresh-modal');
        if (!$modal.length || $modal.prop('hidden')) {
            return;
        }

        const delay = Math.max(0, 350 - (Date.now() - autoRefreshShownAt));
        window.clearTimeout(autoRefreshHideTimer);
        autoRefreshHideTimer = window.setTimeout(function () {
            $modal.prop('hidden', true).attr('aria-hidden', 'true');
            autoRefreshHideTimer = null;
        }, delay);
    }

    function syncCurrentTime(epoch, offset) {
        if (epoch) {
            currentTime = parseInt(epoch, 10) * 1000;
            currentTimeOffset = parseInt(offset || 0, 10) * 1000;
            currentTimeStarted = Date.now();
        }
    }

    function updateCurrentTime() {
        if (!currentTime) {
            return;
        }

        const now = new Date(currentTime + (Date.now() - currentTimeStarted) + currentTimeOffset);
        let hour = now.getUTCHours();
        const minute = String(now.getUTCMinutes()).padStart(2, '0');
        const second = String(now.getUTCSeconds()).padStart(2, '0');
        let label;

        if (parseInt(cfg.clock24 || 0, 10) === 1) {
            label = String(hour).padStart(2, '0') + ':' + minute + ':' + second;
        } else {
            const period = hour >= 12 ? 'pm' : 'am';
            hour = hour % 12 || 12;
            label = hour + ':' + minute + ':' + second + ' ' + period;
        }

        $('.gs-health-current-time').text(label);
    }

    function renderedQueueArgs() {
        const table = $content.find('.gs-ticket-results .gs-ticket-table')[0];
        if (!table) {
            return null;
        }

        const $filters = $content.find('.gs-working-filters');
        return {
            filter: table.dataset.filter,
            search: table.dataset.search || '',
            paged: Number(table.dataset.page) || 1,
            queue_status: $filters.find('[name="queue_status"] option[selected]').val() || '',
            priority: $filters.find('[name="priority"] option[selected]').val() || '',
            date_from: $filters.find('[name="date_from"]').attr('value') || '',
            date_to: $filters.find('[name="date_to"]').attr('value') || ''
        };
    }

    function ticketReturnQueue() {
        return history.state && history.state.returnQueue;
    }

    function scrollToLatestReply() {
        const message = $content.find('.gs-thread > .gs-message-agent, .gs-thread > .gs-message-customer').last()[0];
        if (!message) {
            return false;
        }

        window.requestAnimationFrame(function () {
            if (message.isConnected) {
                const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                $('html, body').stop(true);
                message.scrollIntoView({block: 'start', behavior: reducedMotion ? 'instant' : 'smooth'});
            }
        });
        return true;
    }

    function selectedTicketIds() {
        return $content.find('.gs-ticket-select:checked').map(function () {
            return parseInt(this.value || 0, 10);
        }).get().filter(function (id) {
            return id > 0;
        });
    }

    function updateBulkSelection() {
        const $tickets = $content.find('.gs-ticket-select');
        const selected = selectedTicketIds().length;
        const total = $tickets.length;
        const $master = $content.find('.gs-ticket-select-all');

        $master
            .prop('checked', total > 0 && selected === total)
            .prop('indeterminate', selected > 0 && selected < total);

        $content.find('.gs-bulk-close-selected, .gs-bulk-reopen-selected, .gs-bulk-trash-selected, .gs-bulk-delete-selected').each(function () {
            const $button = $(this);
            const base = $button.data('label') || $button.text().replace(/\s+\(\d+\)$/, '');
            $button
                .data('label', base)
                .prop('disabled', selected === 0)
                .text(base + (selected ? ' (' + selected + ')' : ''));
        });

        $content.find('.gs-bulk-selected-count').text(selected ? selected + ' selected' : '');
    }

    function countMessage(one, many, count) {
        return String(count === 1 ? one : many).replace('%d', count);
    }

    function reloadBulkTickets(filter, firstPage) {
        const args = renderedQueueArgs() || {};
        args.filter = filter;
        if (firstPage) {
            args.paged = 1;
        }
        loadTab('tickets', args, true);
    }

    function ticketListCanRefresh() {
        const $active = $(document.activeElement);
        const editing = $active.closest('#gs-content').length > 0 &&
            $active.is('input, textarea, select, [contenteditable="true"]');

        return $content.attr('data-tab') === 'tickets' &&
            $content.find('.gs-ticket-table').length > 0 &&
            !$content.hasClass('is-loading') &&
            $('.gs-modal:not([hidden])').length === 0 &&
            !editing;
    }

    function updateMailHealth(data) {
        $('.gs-health-polling').text(data.polling ? 'On' : 'Paused');
        $('.gs-health-cron').text(data.cronHealthLabel || 'Unknown');
        $('.gs-health-last-check').text(data.lastCheckLabel || 'Never');
        $('.gs-health-next-check').text(data.nextCheckLabel || 'Not scheduled');
        syncCurrentTime(data.currentTime, data.currentTimeOffset);
        updateCurrentTime();
    }

    function refreshTarget(nextCheck) {
        nextCheck = parseInt(nextCheck || 0, 10);
        return nextCheck ? Math.floor((nextCheck + 90) / 60) * 60 : 0;
    }

    function nextWholeMinute() {
        return Math.ceil((Date.now() + 250) / 60000) * 60000;
    }

    function scheduleMailStatus(nextCheck, polling, retry) {
        window.clearTimeout(mailStatusTimer);
        mailStatusTimer = null;
        mailPolling = !!polling;
        nextMailCheck = parseInt(nextCheck || 0, 10);

        if (!mailPolling || !nextMailCheck) {
            mailStatusDue = 0;
            return;
        }

        mailStatusDue = refreshTarget(nextMailCheck) * 1000;
        const target = retry ? nextWholeMinute() : mailStatusDue;
        const delay = Math.max(0, target - Date.now());

        mailStatusTimer = window.setTimeout(function () {
            mailStatusTimer = null;
            if (document.hidden) {
                return;
            }
            refreshMailStatus(true);
        }, Math.min(delay, 2147483000));
    }

    function refreshMailStatus(refreshTickets) {
        if (mailStatusRequest) {
            return;
        }

        mailStatusRequest = ajax('guru_support_mail_status', {}).done(function (res) {
            if (!res || !res.success) {
                return;
            }

            const data = res.data || {};
            const check = parseInt(data.lastCheck || 0, 10);
            const ran = check > lastMailCheck;

            lastMailCheck = Math.max(lastMailCheck, check);
            mailPolling = !!data.polling;
            nextMailCheck = parseInt(data.nextCheck || 0, 10);

            updateMailHealth(data);
            updateMenuBadge(data.newCount);

            if (refreshTickets && ran && ticketListCanRefresh()) {
                loadTab('tickets', renderedQueueArgs() || {}, false, false, true);
            }

            const overdue = mailPolling && nextMailCheck && Date.now() >= (refreshTarget(nextMailCheck) * 1000);
            scheduleMailStatus(nextMailCheck, mailPolling, overdue);
        }).always(function () {
            mailStatusRequest = null;
        });
    }

    function destroyEditors() {
        closeEmojiPicker(false);
        emojiEditor = null;
        emojiBookmark = null;

        if (!window.wp || !wp.editor || !wp.editor.remove) {
            return;
        }
        $content.find('.gs-rich-editor').each(function () {
            try {
                wp.editor.remove(this.id);
            } catch (e) {}
        });
    }


    const emojiData = Array.isArray(window.GuruSupportDeskEmojiData) ? window.GuruSupportDeskEmojiData : [];
    const emojiUsageKey = 'guruSupportDeskEmojiUsage:' + parseInt(cfg.currentUserId || 0, 10);
    const emojiFallback = ['👍', '😊', '😂', '❤️', '✅', '🙏', '🎉', '🙂', '😉', '👏', '🔥', '💯', '📦', '🚚', '📧', '📞', '💻', '🔧', '⚠️', '❌', '👀', '🤔', '😃', '😄'];
    const emojiByValue = {};
    let emojiAllList = null;
    let emojiEditor = null;
    let emojiBookmark = null;
    let emojiAnchor = null;
    let emojiMode = 'used';
    let emojiRenderList = [];
    let emojiRenderOffset = 0;
    let emojiOpenTimer = null;

    emojiData.forEach(function (row) {
        if (row && row[0]) {
            emojiByValue[row[0]] = row;
        }
    });

    function emojiUsage() {
        try {
            const value = JSON.parse(window.localStorage.getItem(emojiUsageKey) || '{}');
            return value && typeof value === 'object' ? value : {};
        } catch (e) {
            return {};
        }
    }

    function rememberEmoji(value) {
        const usage = emojiUsage();
        usage[value] = Math.min(999999, parseInt(usage[value] || 0, 10) + 1);

        try {
            window.localStorage.setItem(emojiUsageKey, JSON.stringify(usage));
        } catch (e) {}
    }

    function mostUsedEmojis() {
        const usage = emojiUsage();
        const used = Object.keys(usage)
            .filter(function (value) {
                return emojiByValue[value];
            })
            .sort(function (a, b) {
                return (usage[b] - usage[a]) || ((emojiByValue[a][1] || '').localeCompare(emojiByValue[b][1] || ''));
            })
            .map(function (value) {
                return emojiByValue[value];
            });

        emojiFallback.forEach(function (value) {
            if (used.length >= 48) {
                return;
            }
            if (emojiByValue[value] && !used.some(function (row) { return row[0] === value; })) {
                used.push(emojiByValue[value]);
            }
        });

        return used.slice(0, 48);
    }

    function allEmojis() {
        if (emojiAllList) {
            return emojiAllList;
        }

        const base = [];
        const variants = [];

        emojiData.forEach(function (row) {
            if (/skin tone/i.test(row[1] || '')) {
                variants.push(row);
            } else {
                base.push(row);
            }
        });

        emojiAllList = base.concat(variants);
        return emojiAllList;
    }

    function ensureEmojiPicker() {
        let $picker = $('#gs-emoji-picker');
        if ($picker.length) {
            return $picker;
        }

        $picker = $('<div>', {
            id: 'gs-emoji-picker',
            class: 'gs-emoji-picker',
            role: 'dialog',
            'aria-modal': 'false',
            'aria-label': cfg.emojiPickerLabel || 'Emoji picker',
            hidden: true
        }).append(
            $('<div>', {class: 'gs-emoji-search'}).append(
                $('<input>', {
                    type: 'search',
                    class: 'gs-emoji-search-input',
                    placeholder: cfg.emojiSearchPlaceholder || 'Search emojis',
                    'aria-label': cfg.emojiSearchPlaceholder || 'Search emojis'
                }).attr('autocomplete', 'off'),
                $('<button>', {
                    type: 'button',
                    class: 'gs-emoji-close',
                    'aria-label': cfg.emojiCloseLabel || 'Close emoji picker',
                    title: cfg.emojiCloseLabel || 'Close emoji picker',
                    text: '×'
                })
            ),
            $('<div>', {class: 'gs-emoji-tabs', role: 'tablist'}).append(
                $('<button>', {
                    type: 'button',
                    class: 'gs-emoji-tab is-active',
                    'data-mode': 'used',
                    role: 'tab',
                    'aria-selected': 'true',
                    text: cfg.emojiMostUsed || 'Most Used'
                }),
                $('<button>', {
                    type: 'button',
                    class: 'gs-emoji-tab',
                    'data-mode': 'all',
                    role: 'tab',
                    'aria-selected': 'false',
                    text: cfg.emojiAll || 'All'
                })
            ),
            $('<div>', {class: 'gs-emoji-grid', role: 'listbox', 'aria-label': cfg.emojiPickerLabel || 'Emoji picker'}),
            $('<p>', {class: 'gs-emoji-empty', hidden: true, text: cfg.emojiNoResults || 'No emojis found.'})
        );

        $('body').append($picker);

        $picker.on('input', '.gs-emoji-search-input', renderEmojiPicker);
        $picker.on('click', '.gs-emoji-close', function () {
            closeEmojiPicker(true);
        });
        $picker.on('click', '.gs-emoji-tab', function () {
            emojiMode = $(this).data('mode') === 'all' ? 'all' : 'used';
            $picker.find('.gs-emoji-search-input').val('');
            $picker.find('.gs-emoji-tab')
                .removeClass('is-active')
                .attr('aria-selected', 'false');
            $(this).addClass('is-active').attr('aria-selected', 'true');
            renderEmojiPicker();
        });
        $picker.on('click', '.gs-emoji-item', function () {
            insertEmoji($(this).data('emoji') || '');
        });
        $picker.find('.gs-emoji-grid').on('scroll', function () {
            if (this.scrollTop + this.clientHeight >= this.scrollHeight - 80) {
                appendEmojiChunk();
            }
        });

        return $picker;
    }

    function emojiSearchResults(query) {
        const terms = String(query || '').toLowerCase().trim().split(/\s+/).filter(Boolean);
        if (!terms.length) {
            return emojiMode === 'all' ? allEmojis() : mostUsedEmojis();
        }

        return emojiData.filter(function (row) {
            const haystack = (row[2] || row[1] || '').toLowerCase();
            return terms.every(function (term) {
                return haystack.indexOf(term) !== -1;
            });
        });
    }

    function appendEmojiChunk() {
        const $picker = $('#gs-emoji-picker');
        const $grid = $picker.find('.gs-emoji-grid');
        const end = Math.min(emojiRenderOffset + 96, emojiRenderList.length);

        for (let i = emojiRenderOffset; i < end; i += 1) {
            const row = emojiRenderList[i];
            $('<button>', {
                type: 'button',
                class: 'gs-emoji-item',
                role: 'option',
                title: row[1] || row[0],
                'aria-label': row[1] || row[0],
                text: row[0]
            }).attr('data-emoji', row[0]).appendTo($grid);
        }

        emojiRenderOffset = end;
    }

    function renderEmojiPicker() {
        const $picker = ensureEmojiPicker();
        const query = $picker.find('.gs-emoji-search-input').val() || '';
        const $grid = $picker.find('.gs-emoji-grid');

        emojiRenderList = emojiSearchResults(query);
        emojiRenderOffset = 0;
        $grid.empty().scrollTop(0);
        $picker.find('.gs-emoji-empty').prop('hidden', emojiRenderList.length > 0);

        appendEmojiChunk();
    }

    function resolveEmojiAnchor(editor, target) {
        const label = cfg.emojiButtonLabel || 'Emoji';
        let node = target && target.nodeType ? target : null;

        if (!node && target && target.target && target.target.nodeType) {
            node = target.target;
        }
        if (node) {
            const $target = $(node);
            const $control = $target.closest('.mce-btn, .tox-tbtn, button');
            if ($control.length) {
                return $control.get(0);
            }
        }

        let container = null;
        try {
            container = editor && editor.getContainer ? editor.getContainer() : null;
        } catch (e) {}

        const $scope = container ? $(container) : $('#wp-' + (editor ? editor.id : 'gs-agent-reply') + '-wrap');
        let $button = $scope.find('.mce-btn, .tox-tbtn, button').filter(function () {
            const $candidate = $(this);
            const candidateLabel = $candidate.attr('aria-label') || $candidate.attr('title') || '';
            return candidateLabel === label;
        }).first();

        if (!$button.length) {
            $button = $scope.find('.mce-btn, .tox-tbtn').filter(function () {
                return $.trim($(this).text()) === '😊';
            }).first();
        }
        if ($button.length) {
            return $button.get(0);
        }

        return $scope.find('.mce-toolbar-grp, .tox-toolbar, .mce-toolbar').first().get(0) || null;
    }

    function positionEmojiPicker() {
        const $picker = $('#gs-emoji-picker');
        if (!$picker.length || !$picker.hasClass('is-open')) {
            return;
        }

        if (!emojiAnchor || !document.contains(emojiAnchor)) {
            emojiAnchor = resolveEmojiAnchor(emojiEditor, null);
        }

        const width = $picker.outerWidth();
        const height = $picker.outerHeight();
        const margin = 8;

        if (!emojiAnchor || !document.contains(emojiAnchor)) {
            const left = Math.max(margin, Math.round((window.innerWidth - width) / 2));
            const top = Math.max(margin, Math.round((window.innerHeight - height) / 2));
            $picker.css({left: left + 'px', top: top + 'px'});
            return;
        }

        const rect = emojiAnchor.getBoundingClientRect();
        let left = rect.left;
        let top = rect.bottom + margin;

        if (left + width > window.innerWidth - margin) {
            left = Math.max(margin, window.innerWidth - width - margin);
        }
        if (top + height > window.innerHeight - margin) {
            top = Math.max(margin, rect.top - height - margin);
        }

        $picker.css({left: left + 'px', top: top + 'px'});
    }

    function openEmojiPicker(editor, target) {
        try {
            const $picker = ensureEmojiPicker();

            emojiEditor = editor;
            emojiBookmark = null;
            try {
                emojiBookmark = editor.selection.getBookmark(2, true);
            } catch (e) {}

            emojiAnchor = resolveEmojiAnchor(editor, target);
            emojiMode = 'used';
            $picker.find('.gs-emoji-search-input').val('');
            $picker.find('.gs-emoji-tab')
                .removeClass('is-active')
                .attr('aria-selected', 'false')
                .filter('[data-mode="used"]')
                .addClass('is-active')
                .attr('aria-selected', 'true');

            renderEmojiPicker();
            $picker.removeAttr('hidden').attr('aria-hidden', 'false').addClass('is-open');
            positionEmojiPicker();
            $picker.find('.gs-emoji-search-input').trigger('focus');

            if (!$picker.is(':visible')) {
                notice(cfg.emojiPickerFailure || 'Emoji picker could not be displayed.', false);
            }
        } catch (e) {
            notice(cfg.emojiPickerFailure || 'Emoji picker could not be displayed.', false);
        }
    }

    function queueEmojiPicker(editor, target) {
        const anchor = target && target.nodeType ? target : (target && target.target && target.target.nodeType ? target.target : null);

        window.clearTimeout(emojiOpenTimer);
        emojiOpenTimer = window.setTimeout(function () {
            emojiOpenTimer = null;
            const $picker = $('#gs-emoji-picker');
            if ($picker.length && $picker.hasClass('is-open')) {
                closeEmojiPicker(false);
                return;
            }
            openEmojiPicker(editor, anchor);
        }, 0);
    }

    function closeEmojiPicker(restoreFocus) {
        const $picker = $('#gs-emoji-picker');
        if (!$picker.length || !$picker.hasClass('is-open')) {
            return;
        }

        window.clearTimeout(emojiOpenTimer);
        emojiOpenTimer = null;
        $picker.attr('hidden', 'hidden').attr('aria-hidden', 'true').removeClass('is-open');
        if (restoreFocus && emojiEditor) {
            emojiEditor.focus();
        }
        emojiAnchor = null;
    }

    function insertEmoji(value) {
        if (!value || !emojiEditor) {
            return;
        }

        const editor = emojiEditor;
        editor.focus();
        // Always append picked emojis to the end of the reply/note body.
        // The bookmark captured when the picker first opened can point before
        // the previous emoji when the picker is opened again.
        editor.selection.select(editor.getBody(), true);
        editor.selection.collapse(false);
        editor.insertContent(value);
        emojiBookmark = null;
        rememberEmoji(value);
        updateCloseActionState();
        closeEmojiPicker(false);
    }

    $(document).on('click', '#wp-gs-agent-reply-wrap .mce-btn, #wp-gs-agent-reply-wrap .tox-tbtn, #wp-gs-agent-reply-wrap button', function (e) {
        const $control = $(this).closest('.mce-btn, .tox-tbtn, button');
        const label = cfg.emojiButtonLabel || 'Emoji';
        const controlLabel = $control.attr('aria-label') || $control.attr('title') || '';
        const isEmoji = controlLabel === label || $.trim($control.text()) === '😊';

        if (!isEmoji) {
            return;
        }

        const editor = window.tinymce ? tinymce.get('gs-agent-reply') : null;
        if (!editor) {
            return;
        }

        e.preventDefault();
        e.stopPropagation();
        queueEmojiPicker(editor, $control.get(0));
    });

    document.addEventListener('click', function (e) {
        const target = e.target && e.target.nodeType ? e.target : null;
        if (!target || !target.closest) {
            return;
        }

        const wrap = target.closest('#wp-gs-agent-reply-wrap');
        if (!wrap) {
            return;
        }

        const control = target.closest('.mce-btn, .tox-tbtn, button');
        if (!control) {
            return;
        }

        const $control = $(control);
        const label = cfg.emojiButtonLabel || 'Emoji';
        const controlLabel = $control.attr('aria-label') || $control.attr('title') || '';
        if (controlLabel !== label && $.trim($control.text()) !== '😊') {
            return;
        }

        const editor = window.tinymce ? tinymce.get('gs-agent-reply') : null;
        if (editor) {
            queueEmojiPicker(editor, control);
        }
    }, true);

    $(document).on('mousedown', function (e) {
        const $picker = $('#gs-emoji-picker');
        if (
            $picker.length &&
            $picker.hasClass('is-open') &&
            !$(e.target).closest('#gs-emoji-picker').length &&
            !$(e.target).closest('#wp-gs-agent-reply-wrap .mce-btn, #wp-gs-agent-reply-wrap .tox-tbtn').length
        ) {
            closeEmojiPicker(false);
        }
    });

    $(document).on('keydown', function (e) {
        const $picker = $('#gs-emoji-picker');
        if (e.key === 'Escape' && $picker.length && $picker.hasClass('is-open')) {
            e.preventDefault();
            closeEmojiPicker(true);
        }
    });

    $(window).on('resize scroll', function () {
        positionEmojiPicker();
    });

    let editorInitAttempts = 0;
    let editorInitTimer = null;

    function editorApiReady() {
        return !!(
            window.wp &&
            wp.editor &&
            wp.editor.initialize &&
            wp.editor.getDefaultSettings
        );
    }

    const inlineUploadCounts = {};

    function inlineUploadState(editorId, busy, message, isError) {
        inlineUploadCounts[editorId] = Math.max(0, (inlineUploadCounts[editorId] || 0) + (busy ? 1 : -1));
        const editor = window.tinymce ? tinymce.get(editorId) : null;

        if (editor && editor.setProgressState) {
            editor.setProgressState(inlineUploadCounts[editorId] > 0);
        }

        const $wrap = $('#wp-' + editorId + '-wrap');
        if (!$wrap.length) {
            return;
        }

        let $status = $wrap.next('.gs-inline-upload-status');
        if (!$status.length) {
            $status = $('<div class="gs-inline-upload-status" aria-live="polite"></div>').insertAfter($wrap);
        }

        if (inlineUploadCounts[editorId] > 0) {
            $status.removeClass('is-error').text(message || cfg.uploadingImage || 'Uploading image...').prop('hidden', false);
        } else if (isError && message) {
            $status.addClass('is-error').text(message).prop('hidden', false);
            window.setTimeout(function () {
                $status.prop('hidden', true);
            }, 5000);
        } else {
            $status.prop('hidden', true).text('');
        }
    }

    function inlineImageFilename(filename, blob) {
        const extensions = { 'image/png': 'png', 'image/jpeg': 'jpg', 'image/gif': 'gif', 'image/webp': 'webp' };
        const ext = extensions[blob.type];
        const base = String(filename || 'pasted-image').replace(/\.[^.]+$/, '').replace(/[^a-zA-Z0-9._-]/g, '-') || 'pasted-image';
        return ext ? base + '.' + ext : (filename || 'pasted-image.png');
    }

    function uploadInlineImage(editorId, blobInfo, success, failure) {
        if (!cfg.inlineToken || !cfg.inlineNonce) {
            failure(cfg.uploadImageFailed || 'The pasted image could not be uploaded.');
            return;
        }

        const blob = blobInfo.blob();
        const filename = blobInfo.filename ? blobInfo.filename() : 'pasted-image.png';
        const fd = new FormData();
        let uploadError = '';

        fd.append('action', 'guru_support_inline_upload');
        fd.append('nonce', cfg.inlineNonce);
        fd.append('inline_token', cfg.inlineToken);
        fd.append('ticket', parseInt($('#' + editorId).attr('data-ticket') || 0, 10));
        if (parseInt(cfg.frontendAgent || 0, 10) === 1) {
            fd.append('frontend_agent', '1');
        }
        fd.append('image', blob, inlineImageFilename(filename, blob));

        inlineUploadState(editorId, true, cfg.uploadingImage || 'Uploading image...');

        $.ajax({
            url: cfg.ajaxUrl,
            method: 'POST',
            data: fd,
            processData: false,
            contentType: false
        }).done(function (res) {
            if (res && res.success && res.data && res.data.location) {
                success(res.data.location);
                return;
            }

            uploadError = (res && res.data && res.data.message) || cfg.uploadImageFailed || 'The pasted image could not be uploaded.';
            failure(uploadError);
        }).fail(function (xhr) {
            uploadError = (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) ||
                (xhr.status === 413 ? 'The pasted image exceeds the server upload limit.' : '') ||
                (xhr.status === 403 ? 'The image upload was blocked. Check the server security rules and try again.' : '') ||
                cfg.uploadImageFailed || 'The pasted image could not be uploaded.';
            failure(uploadError);
        }).always(function () {
            inlineUploadState(editorId, false, uploadError, !!uploadError);
        });
    }

    function initEditors() {
        if (!editorApiReady()) {
            editorInitAttempts += 1;
            if (editorInitAttempts <= 30) {
                window.clearTimeout(editorInitTimer);
                editorInitTimer = window.setTimeout(initEditors, 100);
            }
            return;
        }

        editorInitAttempts = 0;
        window.clearTimeout(editorInitTimer);

        $content.find('.gs-rich-editor').each(function () {
            if (!this.id || $(this).closest('.gs-modal[hidden]').length) {
                return;
            }
            if ($('#wp-' + this.id + '-wrap').length || (window.tinymce && tinymce.get(this.id))) {
                return;
            }

            const isEmailDesignEditor = this.id === 'gs-email-header' || this.id === 'gs-email-footer';

            if (isEmailDesignEditor) {
                wp.editor.initialize(this.id, {
                    tinymce: {
                        wpautop: true,
                        toolbar1: 'formatselect,bold,italic,bullist,numlist,blockquote,alignleft,aligncenter,alignright,link,unlink,fullscreen,wp_adv',
                        toolbar2: 'strikethrough,hr,forecolor,pastetext,removeformat,charmap,outdent,indent,undo,redo,wp_help'
                    },
                    quicktags: true,
                    mediaButtons: true
                });
                return;
            }

            const editorId = this.id;
            wp.editor.initialize(editorId, {
                tinymce: {
                    wpautop: true,
                    plugins: 'charmap colorpicker fullscreen hr image lists paste tabfocus textcolor wordpress wpautoresize wpeditimage wpemoji wpgallery wplink wptextpattern',
                    toolbar1: 'formatselect bold italic bullist numlist blockquote alignleft aligncenter alignright link unlink undo redo' + (editorId === 'gs-agent-reply' ? ' gs_emoji' : ''),
                    paste_data_images: true,
                    automatic_uploads: true,
                    content_style: 'img{max-width:100%;height:auto;}',
                    images_upload_handler: function (blobInfo, success, failure) {
                        uploadInlineImage(editorId, blobInfo, success, failure);
                    },
                    setup: function (editor) {
                        if (editorId === 'gs-agent-reply') {
                            editor.addButton('gs_emoji', {
                                text: '😊',
                                tooltip: cfg.emojiButtonLabel || 'Emoji',
                                onclick: function (e) {
                                    queueEmojiPicker(editor, e || null);
                                }
                            });
                            editor.on('input change keyup SetContent Undo Redo', updateCloseActionState);
                        }
                    }
                },
                quicktags: true,
                mediaButtons: false
            });
        });
    }

    function editorValue(id) {
        const editor = window.tinymce && tinymce.get(id);
        if (editor && !editor.isHidden()) {
            return editor.getContent();
        }
        return $('#' + id).val() || '';
    }

    function composerNotice(message, ok) {
        const $local = $content.find('.gs-composer-notice');

        if (!message) {
            $local.prop('hidden', true).text('');
            return;
        }

        $local
            .removeClass('is-error is-success')
            .addClass(ok ? 'is-success' : 'is-error')
            .text(message)
            .prop('hidden', false);
    }

    function requestErrorMessage(xhr, fallback) {
        if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
            return xhr.responseJSON.data.message;
        }

        if (xhr && xhr.status === 403) {
            const reachedWordPress = xhr.getResponseHeader && xhr.getResponseHeader('X-Guru-Support-Desk');

            if (!reachedWordPress) {
                return 'The web server or security firewall blocked this reply before Guru Support Desk received it (HTTP 403).';
            }

            return 'WordPress rejected this reply (HTTP 403). Reload the Support Desk page and try again.';
        }

        if (xhr && xhr.status) {
            return fallback + ' (HTTP ' + xhr.status + ')';
        }

        return fallback;
    }

    function refreshSecurityTokens() {
        return $.post(cfg.ajaxUrl, {
            action: 'guru_support_refresh_nonce'
        }).then(function (res) {
            if (!res || !res.success || !res.data || !res.data.nonce) {
                return $.Deferred().reject().promise();
            }

            cfg.nonce = res.data.nonce;
            if (res.data.inlineNonce) {
                cfg.inlineNonce = res.data.inlineNonce;
            }

            return res;
        });
    }

    function encodeReplyBody(value) {
        const bytes = new TextEncoder().encode(value || '');
        const parts = [];
        const chunkSize = 8192;

        for (let offset = 0; offset < bytes.length; offset += chunkSize) {
            parts.push(String.fromCharCode.apply(null, bytes.subarray(offset, offset + chunkSize)));
        }

        return btoa(parts.join(''));
    }

    function editorHasPendingInlineImage(editorId) {
        const html = editorValue(editorId);
        return /<img\b[^>]*\bsrc\s*=\s*(["'])(?:data:image\/|blob:)/i.test(html);
    }

    function flushInlineImages(editorId) {
        const deferred = $.Deferred();
        const editor = window.tinymce ? tinymce.get(editorId) : null;

        if (!editor || (!editorHasPendingInlineImage(editorId) && !(inlineUploadCounts[editorId] || 0))) {
            deferred.resolve();
            return deferred.promise();
        }

        const deadline = Date.now() + 30000;
        let settled = false;

        function finish(ok, message) {
            if (settled) {
                return;
            }
            settled = true;
            if (ok) {
                deferred.resolve();
            } else {
                deferred.reject(message || cfg.waitForImages || 'Wait for pasted images to finish uploading before sending.');
            }
        }

        function check() {
            if (settled) {
                return;
            }

            if (!(inlineUploadCounts[editorId] || 0) && !editorHasPendingInlineImage(editorId)) {
                finish(true);
                return;
            }

            if (Date.now() >= deadline) {
                finish(false, cfg.waitForImages || 'Wait for pasted images to finish uploading before sending.');
                return;
            }

            window.setTimeout(check, 100);
        }

        try {
            if (typeof editor.uploadImages === 'function') {
                const result = editor.uploadImages(check);
                if (result && typeof result.then === 'function') {
                    result.then(check, check);
                }
            } else if (editor.editorUpload && typeof editor.editorUpload.uploadImagesAuto === 'function') {
                editor.editorUpload.uploadImagesAuto();
            }
        } catch (e) {
            finish(false, cfg.uploadImageFailed || 'The pasted image could not be uploaded.');
            return deferred.promise();
        }

        check();
        return deferred.promise();
    }

    function replyHasContent() {
        const html = editorValue('gs-agent-reply');
        if (!html) {
            return false;
        }

        const $test = $('<div>').html(html);
        const text = ($test.text() || '').replace(/\u00a0/g, ' ').trim();
        return !!text || $test.find('img, video, audio, iframe, object, embed').length > 0;
    }

    function updateCloseActionState() {
        const disabled = replyHasContent();
        const state = disabled ? 'true' : 'false';

        $('.gs-close-ticket')
            .prop('disabled', disabled)
            .attr('aria-disabled', state)
            .attr('title', disabled ? (cfg.closeDisabledWithReply || 'Send or clear the reply before closing the ticket.') : '');

        $('.gs-close-no-reply')
            .prop('disabled', disabled)
            .attr('aria-disabled', state)
            .attr('title', disabled ? (cfg.closeNoReplyDisabled || 'Clear the reply before closing without a reply.') : '');
    }

    function clearEditor(id) {
        if (window.tinymce && tinymce.get(id)) {
            tinymce.get(id).setContent('');
        }
        $('#' + id).val('');
        if (id === 'gs-agent-reply') {
            updateCloseActionState();
        }
    }

    function refreshCcToggle() {
        const $checks = $('.gs-cc-list .gs-cc-checkbox');
        const $toggle = $('.gs-cc-toggle');

        if (!$toggle.length) {
            return;
        }

        if (!$checks.length) {
            $toggle.prop('hidden', true);
            return;
        }

        const allChecked = $checks.filter(':checked').length === $checks.length;
        $toggle
            .prop('hidden', false)
            .text(allChecked ? (cfg.ccUnselectAll || 'Unselect All') : (cfg.ccSelectAll || 'Select All'))
            .attr('data-all-checked', allChecked ? '1' : '0');
    }

    function ccParticipantLabel(cc) {
        const name = String((cc && cc.name) || '').trim();
        const email = String((cc && cc.email) || '').trim();
        return name ? name + ' <' + email + '>' : email;
    }

    function upsertCcOption(cc) {
        if (!cc || !cc.email) {
            return;
        }

        const email = String(cc.email).toLowerCase();
        let $existing = $();

        $('.gs-cc-list .gs-cc-checkbox').each(function () {
            if (String($(this).val() || '').toLowerCase() === email) {
                $existing = $(this);
                return false;
            }
        });

        if ($existing.length) {
            $existing.prop('checked', true);
            $existing.siblings('span').text(ccParticipantLabel(cc));
        } else {
            const $input = $('<input>', {
                type: 'checkbox',
                class: 'gs-cc-checkbox',
                value: cc.email,
                checked: true
            });
            const $label = $('<label>', {class: 'gs-cc-option'});
            $label.append($input).append(document.createTextNode(' ')).append(
                $('<span>').text(ccParticipantLabel(cc))
            );
            $('.gs-cc-list').append($label);
        }

        $('.gs-cc-empty').remove();
        refreshCcToggle();
    }

    function composerStatusLabel(status) {
        const $option = $('.gs-ticket-status option[value="' + status + '"]').first();
        if ($option.length) {
            return $option.text();
        }
        const fallback = {
            new: 'New',
            open: 'Open',
            pending: 'Pending',
            awaiting_reply: 'Awaiting Reply',
            closed: 'Closed'
        };
        return fallback[status] || status;
    }

    function refreshComposer() {
        const $card = $('.gs-reply-card');
        const $mode = $('#gs-composer-mode');
        const $status = $('#gs-composer-status');
        const $button = $('.gs-composer-submit');
        if (!$card.length || !$mode.length || !$status.length || !$button.length) {
            return;
        }

        const mode = $mode.val() === 'note' ? 'note' : 'reply';
        const current = String($card.attr('data-current-status') || $status.attr('data-current-status') || 'open');
        const statuses = mode === 'note'
            ? [current, 'open', 'pending'].filter(function (value, index, values) {
                return values.indexOf(value) === index;
            })
            : ['awaiting_reply', 'open', 'pending'];
        const selected = mode === 'note' ? current : 'awaiting_reply';

        $status.empty();
        statuses.forEach(function (value) {
            $('<option>', {
                value: value,
                text: composerStatusLabel(value),
                selected: value === selected
            }).appendTo($status);
        });

        $button.text(mode === 'note' ? ($button.data('note-label') || 'Save') : ($button.data('reply-label') || 'Send Reply'));
        $('.gs-agent-attachment-row').prop('hidden', mode === 'note');
        $('.gs-send-reply-close').prop('hidden', mode === 'note');
        $('.gs-reply-recipients').prop('hidden', mode === 'note');
        if (mode === 'note') {
            $('.gs-add-cc-form').prop('hidden', true);
        }
        $card.toggleClass('is-note-mode', mode === 'note');
        refreshCcToggle();
        updateCloseActionState();
        updatePrioritySaveState();
    }

    function updateTicketViewState(data) {
        if (!data) {
            return;
        }
        if (data.statusKey) {
            $('.gs-ticket-status').val(data.statusKey).data('previous', data.statusKey);
            $('.gs-reply-card').attr('data-current-status', data.statusKey);
            $('#gs-composer-status').attr('data-current-status', data.statusKey);
        }
        if (data.stateHtml) {
            $('.gs-ticket-state').replaceWith(data.stateHtml);
        }
    }

    function updateMenuBadge(count) {
        const $name = $('#toplevel_page_guru-support .wp-menu-name');
        let $badge = $name.find('.awaiting-mod');
        count = parseInt(count || 0, 10);
        if (count > 0) {
            if (!$badge.length) {
                $name.append(' <span class="awaiting-mod"><span class="pending-count"></span></span>');
                $badge = $name.find('.awaiting-mod');
            }
            $badge.attr('class', 'awaiting-mod count-' + count);
            $badge.find('.pending-count').text(count);
        } else {
            $badge.remove();
        }
    }

    function updateUrl(params, returnQueue, replace) {
        const url = new URL(cfg.pageUrl, window.location.origin);
        Object.keys(params || {}).forEach(function (key) {
            const value = params[key];
            if (value !== '' && value !== 0 && value !== null && typeof value !== 'undefined') {
                url.searchParams.set(key, value);
            }
        });
        const state = returnQueue ? $.extend({}, params, {returnQueue: returnQueue}) : params;
        if (replace) {
            history.replaceState(state, '', url.toString());
        } else {
            history.pushState(state, '', url.toString());
        }
        currentDeskUrl = url.toString();
        currentDeskState = state;
    }

    function tabErrorMessage(tab, xhr, data) {
        const parts = [];
        const payload = data || (xhr && xhr.responseJSON && xhr.responseJSON.data) || null;

        if (payload && payload.message) {
            parts.push(payload.message);
        } else {
            parts.push('Could not load Guru Support Desk.');
        }

        if (payload && payload.debug) {
            parts.push('Debug: ' + payload.debug);
        }

        if (xhr && xhr.status) {
            parts.push('HTTP ' + xhr.status);
        }

        if (tab) {
            parts.push('Tab: ' + tab);
        }

        if (xhr && xhr.responseText && !(xhr.responseJSON && xhr.responseJSON.data)) {
            const raw = $('<div>').html(xhr.responseText).text().replace(/\s+/g, ' ').trim();
            if (raw) {
                parts.push('Response: ' + raw.substring(0, 500));
            }
        }

        return parts.join(' | ');
    }


    function composerHasUnsavedChanges() {
        if (!$content.find('.gs-reply-card').length) {
            return false;
        }

        const html = editorValue('gs-agent-reply');
        if (html) {
            const $test = $('<div>').html(html);
            const text = ($test.text() || '').replace(/\u00a0/g, ' ').trim();
            if (text || $test.find('img, video, audio, iframe, object, embed').length) {
                return true;
            }
        }

        const input = document.getElementById('gs-agent-attachments');
        return !!(input && input.files && input.files.length);
    }

    function confirmUnsavedChanges(callback) {
        const noteMode = $('#gs-composer-mode').val() === 'note';
        const message = noteMode
            ? (cfg.unsavedNoteMessage || 'You have an unsaved note. Leave this ticket and discard it?')
            : (cfg.unsavedReplyMessage || 'You have an unsaved reply. Leave this ticket and discard it?');

        confirmAction(
            message,
            cfg.unsavedLeave || 'Leave Ticket',
            parseInt(cfg.frontendAgent || 0, 10) === 1,
            callback,
            cfg.unsavedTitle || 'Unsaved Changes',
            cfg.unsavedStay || 'Stay on Ticket'
        );
    }


    function elevateFrontendModals() {
        if (parseInt(cfg.frontendAgent || 0, 10) !== 1) {
            return;
        }

        let $root = $('#gs-agent-modal-root');
        if (!$root.length) {
            $root = $('<div>', {
                id: 'gs-agent-modal-root',
                class: 'guru-support-agent-desk gs-agent-modal-root'
            }).appendTo(document.body);
        }

        [
            '#gs-confirm-modal',
            '#gs-auto-refresh-modal',
            '#gs-merge-modal',
            '#gs-add-ticket-modal',
            '#gs-customer-tickets-modal',
            '#gs-agent-disable-modal'
        ].forEach(function (selector) {
            const $modal = $(selector);
            if ($modal.length && !$modal.parent().is($root)) {
                $modal.appendTo($root);
            }
        });
    }

    function loadTab(tab, args, push, scrollTop, autoRefresh, bypassUnsaved, successMessage) {
        args = args || {};

        if (!bypassUnsaved && composerHasUnsavedChanges()) {
            confirmUnsavedChanges(function () {
                clearEditor('gs-agent-reply');
                const input = document.getElementById('gs-agent-attachments');
                if (input) {
                    input.value = '';
                }
                loadTab(tab, args, push, scrollTop, autoRefresh, true, successMessage);
            });
            return;
        }

        const openingTicket = tab === 'tickets' && Number(args.ticket) > 0;
        const returnQueue = openingTicket ? renderedQueueArgs() || ticketReturnQueue() : null;
        const previousTicket = Number($content.find('.gs-ticket-subject-wrap').attr('data-ticket'));

        if (autoRefresh) {
            showAutoRefreshModal();
        }
        $content.addClass('is-loading');

        ajax('guru_support_tab', $.extend({tab: tab}, args)).done(function (res) {
            if (!res.success) {
                notice(tabErrorMessage(tab, null, res.data), false);
                console.error('Guru Support Desk tab load failed:', tab, res);
                return;
            }

            destroyEditors();
            $content.html(res.data.html).attr('data-tab', tab);
            elevateFrontendModals();
            $('.gs-tab').removeClass('is-active');
            $('.gs-tab[data-tab="' + tab + '"]').addClass('is-active');

            initEditors();
            initColorPickers();
            refreshComposer();
            updateBulkSelection();
            updateMenuBadge(res.data.newCount);

            if (tab === 'tickets') {
                const actualPage = parseInt($content.find('.gs-ticket-table').data('page') || 0, 10);
                if (actualPage) {
                    args.paged = actualPage;
                }
            }

            if (push !== false) {
                updateUrl($.extend({tab: tab}, args), returnQueue);
            }
            if (tab === 'settings') {
                updateButtonPreview();
            }
            if (successMessage) {
                notice(successMessage, true);
            }
            const $thread = openingTicket ? $content.find('.gs-thread') : $();
            if ($thread.length && !autoRefresh && previousTicket !== Number(args.ticket) && scrollToLatestReply()) {
                return;
            }
            if (scrollTop && !($thread.length && previousTicket === Number(args.ticket))) {
                const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                const $target = successMessage ? $notice : $content;
                const toolbarHeight = $('#wpadminbar').outerHeight() || 0;
                const contentTop = $target.length ? Math.max(0, $target.offset().top - toolbarHeight) : 0;
                $('html, body').stop(true).animate({scrollTop: contentTop}, reducedMotion ? 0 : 350);
            }
        }).fail(function (xhr) {
            notice(tabErrorMessage(tab, xhr), false);
            console.error('Guru Support Desk AJAX failure:', tab, xhr);
        }).always(function () {
            $content.removeClass('is-loading');
            if (autoRefresh) {
                hideAutoRefreshModal();
            }
        });
    }


    let ticketTableSearchTimer = null;
    let ticketTableSearchRequest = null;
    let ticketTableSearchGeneration = 0;
    let customerTableSearchTimer = null;
    let customerTableSearchRequest = null;
    let customerTableSearchGeneration = 0;
    let customerTicketsRequest = null;
    let customerTicketsOpener = null;
    let agentLookupTimer = null;
    let agentLookupRequest = null;
    let agentLookupGeneration = 0;

    function setTicketTableSearchLoading(loading) {
        const $form = $content.find('.gs-ticket-search');
        $form.toggleClass('is-loading', !!loading);
        $form.find('input[type="search"]').attr('aria-busy', loading ? 'true' : 'false');
    }

    function queueTicketTableSearch(term, immediate, pushUrl) {
        term = $.trim(term || '');
        const generation = ++ticketTableSearchGeneration;
        const results = $content.find('.gs-ticket-results')[0];
        if (!results) {
            return;
        }

        window.clearTimeout(ticketTableSearchTimer);
        if (ticketTableSearchRequest && ticketTableSearchRequest.readyState !== 4) {
            ticketTableSearchRequest.abort();
        }
        ticketTableSearchRequest = null;
        setTicketTableSearchLoading(true);

        const run = function () {
            if (generation !== ticketTableSearchGeneration || !results.isConnected) {
                return;
            }

            const args = renderedQueueArgs();
            ticketTableSearchRequest = ajax('guru_support_ticket_search', $.extend({}, args, {
                search: term,
                paged: 1
            }));

            ticketTableSearchRequest.done(function (res) {
                if (generation !== ticketTableSearchGeneration || !results.isConnected) {
                    return;
                }
                if (!res.success) {
                    notice((res.data && res.data.message) || 'Ticket search failed.', false);
                    return;
                }

                $(results).html(res.data.html || '');
                updateBulkSelection();

                const queue = renderedQueueArgs();
                if (queue) {
                    updateUrl($.extend({tab: 'tickets'}, queue), null, !pushUrl);
                }
            }).fail(function (xhr, status) {
                if (status !== 'abort' && generation === ticketTableSearchGeneration && results.isConnected) {
                    notice('Ticket search failed.', false);
                }
            }).always(function () {
                if (generation === ticketTableSearchGeneration) {
                    ticketTableSearchRequest = null;
                    setTicketTableSearchLoading(false);
                }
            });
        };

        if (immediate) {
            run();
        } else {
            ticketTableSearchTimer = window.setTimeout(run, 250);
        }
    }

    function setCustomerTableSearchLoading(loading) {
        const $form = $content.find('.gs-customer-search');
        $form.toggleClass('is-loading', !!loading);
        $form.find('input[type="search"]').attr('aria-busy', loading ? 'true' : 'false');
    }

    function queueCustomerTableSearch(term, immediate, pushUrl) {
        term = $.trim(term || '');
        const generation = ++customerTableSearchGeneration;

        window.clearTimeout(customerTableSearchTimer);
        if (customerTableSearchRequest && customerTableSearchRequest.readyState !== 4) {
            customerTableSearchRequest.abort();
        }
        customerTableSearchRequest = null;
        setCustomerTableSearchLoading(true);

        const run = function () {
            if (generation !== customerTableSearchGeneration) {
                return;
            }

            customerTableSearchRequest = ajax('guru_support_customer_search', {search: term});
            customerTableSearchRequest.done(function (res) {
                if (generation !== customerTableSearchGeneration) {
                    return;
                }
                if (!res.success) {
                    notice((res.data && res.data.message) || 'Customer search failed.', false);
                    return;
                }

                $content.find('.gs-customer-results').html(res.data.html || '');
                if (pushUrl) {
                    updateUrl({tab: 'customers', search: term});
                }
            }).fail(function (xhr, status) {
                if (status !== 'abort' && generation === customerTableSearchGeneration) {
                    notice('Customer search failed.', false);
                }
            }).always(function () {
                if (generation === customerTableSearchGeneration) {
                    customerTableSearchRequest = null;
                    setCustomerTableSearchLoading(false);
                }
            });
        };

        if (immediate) {
            run();
        } else {
            customerTableSearchTimer = window.setTimeout(run, 250);
        }
    }

    function closeCustomerTickets(returnFocus) {
        const $modal = $('#gs-customer-tickets-modal');
        if (!$modal.length) {
            return;
        }

        if (customerTicketsRequest && customerTicketsRequest.readyState !== 4) {
            customerTicketsRequest.abort();
        }
        customerTicketsRequest = null;
        $modal.prop('hidden', true);

        if (!$('.gs-modal:not([hidden])').length) {
            $('body').removeClass('gs-modal-open');
        }

        $('#gs-customer-tickets-body').empty();

        if (returnFocus && customerTicketsOpener) {
            $(customerTicketsOpener).trigger('focus');
        }
        customerTicketsOpener = null;
    }

    function openCustomerTickets(button) {
        const $button = $(button);
        const $modal = $('#gs-customer-tickets-modal');
        if (!$modal.length) {
            return;
        }

        if (customerTicketsRequest && customerTicketsRequest.readyState !== 4) {
            customerTicketsRequest.abort();
        }

        customerTicketsOpener = button;
        $('#gs-customer-tickets-title').text('Tickets for ' + ($button.data('name') || $button.data('email') || 'Customer'));
        $('#gs-customer-tickets-email').text($button.data('email') || '');
        $('#gs-customer-tickets-body').html('<div class="gs-customer-tickets-loading"><span class="spinner is-active"></span><span>Loading tickets...</span></div>');
        $modal.prop('hidden', false);
        $('body').addClass('gs-modal-open');

        window.setTimeout(function () {
            $modal.find('.gs-modal-close').trigger('focus');
        }, 0);

        customerTicketsRequest = ajax('guru_support_customer_tickets', {
            user: $button.data('user') || 0,
            email: $button.data('email') || '',
            name: $button.data('name') || ''
        });

        customerTicketsRequest.done(function (res) {
            if (!res.success) {
                $('#gs-customer-tickets-body').html('<p class="gs-customer-ticket-empty">Could not load customer tickets.</p>');
                return;
            }

            $('#gs-customer-tickets-title').text('Tickets for ' + (res.data.name || $button.data('name') || 'Customer'));
            $('#gs-customer-tickets-email').text(res.data.email || $button.data('email') || '');
            $('#gs-customer-tickets-body').html(res.data.html || '');
        }).fail(function (xhr, status) {
            if (status !== 'abort') {
                $('#gs-customer-tickets-body').html('<p class="gs-customer-ticket-empty">Could not load customer tickets.</p>');
            }
        }).always(function () {
            customerTicketsRequest = null;
        });
    }

    function setAgentLookupLoading(loading) {
        const $lookup = $content.find('.gs-agent-lookup');
        $lookup.toggleClass('is-loading', !!loading);
        $lookup.find('#gs-agent-lookup-input').attr('aria-busy', loading ? 'true' : 'false');
    }

    function closeAgentLookupResults() {
        $content.find('.gs-agent-lookup-results').empty().prop('hidden', true);
    }

    function renderAgentLookupResults(users) {
        const $results = $content.find('.gs-agent-lookup-results');
        $results.empty();

        if (!users || !users.length) {
            $('<span class="gs-agent-lookup-empty">No matching WordPress users found.</span>').appendTo($results);
            $results.prop('hidden', false);
            return;
        }

        users.forEach(function (user) {
            const $button = $('<button type="button" class="gs-agent-lookup-item" role="option"></button>')
                .attr('data-id', user.id || 0)
                .attr('data-login', user.login || '')
                .attr('data-email', user.email || '');
            $('<strong></strong>').text(user.name || user.login || user.email || 'WordPress User').appendTo($button);
            $('<small></small>').text((user.login || '') + ((user.login && user.email) ? ' · ' : '') + (user.email || '')).appendTo($button);
            $results.append($button);
        });

        $results.prop('hidden', false);
    }

    function queueAgentLookup(term) {
        term = $.trim(term || '');
        const generation = ++agentLookupGeneration;

        window.clearTimeout(agentLookupTimer);
        if (agentLookupRequest && agentLookupRequest.readyState !== 4) {
            agentLookupRequest.abort();
        }
        agentLookupRequest = null;

        $content.find('#gs-agents-form input[name="new_agent_id"]').val('0');

        if (term.length < 2) {
            setAgentLookupLoading(false);
            closeAgentLookupResults();
            return;
        }

        setAgentLookupLoading(true);

        agentLookupTimer = window.setTimeout(function () {
            if (generation !== agentLookupGeneration) {
                return;
            }

            agentLookupRequest = ajax('guru_support_agent_lookup', {term: term});
            agentLookupRequest.done(function (res) {
                if (generation !== agentLookupGeneration) {
                    return;
                }
                if (!res.success) {
                    closeAgentLookupResults();
                    notice((res.data && res.data.message) || 'Agent lookup failed.', false);
                    return;
                }
                renderAgentLookupResults(res.data.users || []);
            }).fail(function (xhr, status) {
                if (status !== 'abort' && generation === agentLookupGeneration) {
                    closeAgentLookupResults();
                    notice('Agent lookup failed.', false);
                }
            }).always(function () {
                if (generation === agentLookupGeneration) {
                    agentLookupRequest = null;
                    setAgentLookupLoading(false);
                }
            });
        }, 250);
    }

    function reloadTickets(filter) {
        loadTab('tickets', {filter: filter || $('.gs-filter.is-active').data('filter') || 'working'}, true);
    }

    $(document).on('click', '.gs-tab', function () {
        loadTab($(this).data('tab'), {}, true);
    });

    $(document).on('click', '.gs-customers-button', function () {
        loadTab('customers', {}, true, true);
    });

    $(document).on('click', '.gs-settings-tab', function () {
        loadTab('settings', {section: $(this).data('section') || 'general'}, true);
    });

    
    $(document).on('change input', '.gs-working-filters [name="date_from"]', function () {
        const $to = $('.gs-working-filters [name="date_to"]');
        const hasFrom = !!$(this).val();
        $to.prop('disabled', !hasFrom);
        if (!hasFrom) {
            $to.val('');
        }
    });

$(document).on('click', '.gs-filter', function () {
        loadTab('tickets', {filter: $(this).data('filter')}, true);
    });

    $(document).on('submit', '.gs-ticket-search', function (e) {
        e.preventDefault();
        const search = $(this).find('input[type="search"]').val() || '';
        if ($(this).hasClass('gs-customer-search')) {
            queueCustomerTableSearch(search, true, true);
        } else {
            queueTicketTableSearch(search, true, true);
        }
    });

    $(document).on('input', '.gs-ticket-search:not(.gs-customer-search) input[type="search"]', function () {
        queueTicketTableSearch($(this).val() || '', false, false);
    });

    $(document).on('input', '.gs-customer-search input[type="search"]', function () {
        queueCustomerTableSearch($(this).val() || '', false, false);
    });

    $(document).on('click', '.gs-view-customer-tickets', function () {
        openCustomerTickets(this);
    });

    $(document).on('click', '[data-gs-customer-tickets-close]', function () {
        closeCustomerTickets(true);
    });

    $(document).on('click', '.gs-customer-ticket-link', function () {
        const ticket = $(this).data('ticket');
        closeCustomerTickets(false);
        loadTab('tickets', {ticket: ticket}, true, true);
    });

    $(document).on('keydown', function (e) {
        const $modal = $('#gs-customer-tickets-modal');
        if (e.key === 'Escape' && $modal.length && !$modal.prop('hidden')) {
            e.preventDefault();
            closeCustomerTickets(true);
        }
    });

    $(document).on('click', '.gs-page', function () {
        const args = renderedQueueArgs() || {};
        args.paged = $(this).data('page');
        loadTab('tickets', args, true);
    });

    $(document).on('click', '.gs-ticket-link', function () {
        loadTab('tickets', {ticket: $(this).data('ticket')}, true, true);
    });

    $(document).on('click', '.gs-customer-link', function (e) {
        e.preventDefault();
        loadTab('customers', {
            customer_user: $(this).data('user') || 0,
            customer_email: $(this).data('email') || ''
        }, true);
    });

    $(document).on('click', '.gs-back-customers', function () {
        loadTab('customers', {}, true);
    });

    $(document).on('click', '.gs-customer-ticket-page', function () {
        const $form = $content.find('.gs-customer-ticket-filters');
        loadTab('customers', {
            customer_user: $(this).data('user') || 0,
            customer_email: $(this).data('email') || '',
            queue_status: $form.find('[name="queue_status"]').val() || '',
            priority: $form.find('[name="priority"]').val() || '',
            date_from: $form.find('[name="date_from"]').val() || '',
            date_to: $form.find('[name="date_to"]').val() || '',
            paged: $(this).data('page') || 1
        }, true);
    });

    $(document).on('click', '.gs-back-tickets', function () {
        const fallback = $(this).data('filter');
        loadTab('tickets', ticketReturnQueue() || (fallback ? {filter: fallback} : {}), true, true);
    });

    $(document).on('change', '.gs-cc-checkbox', refreshCcToggle);

    $(document).on('click', '.gs-cc-toggle', function () {
        const $checks = $('.gs-cc-list .gs-cc-checkbox');
        if (!$checks.length) {
            return;
        }

        const allChecked = $checks.filter(':checked').length === $checks.length;
        $checks.prop('checked', !allChecked);
        refreshCcToggle();
    });

    $(document).on('click', '.gs-add-cc-toggle', function () {
        const $form = $('.gs-add-cc-form');
        $form.prop('hidden', false);
        $form.find('.gs-add-cc-email').trigger('focus');
    });

    $(document).on('click', '.gs-add-cc-cancel', function () {
        const $form = $(this).closest('.gs-add-cc-form');
        $form.prop('hidden', true);
        $form.get(0).reset();
    });

    $(document).on('submit', '.gs-add-cc-form', function (e) {
        e.preventDefault();

        const $form = $(this);
        const $button = $form.find('.gs-add-cc-submit');
        const data = {
            ticket: $form.data('ticket'),
            name: $form.find('.gs-add-cc-name').val() || '',
            email: $form.find('.gs-add-cc-email').val() || ''
        };

        if (!data.email) {
            notice(cfg.ccEmailRequired || 'Enter a valid CC email address.', false);
            return;
        }

        setBusy($button, true);
        ajax('guru_support_add_cc', data).done(function (res) {
            if (!res.success) {
                notice((res.data && res.data.message) || 'CC participant could not be added.', false);
                return;
            }

            upsertCcOption(res.data.cc);
            $form.get(0).reset();
            $form.prop('hidden', true);
            notice(res.data.message || 'CC participant added to the ticket.', true);
        }).fail(function () {
            notice('CC participant could not be added.', false);
        }).always(function () {
            setBusy($button, false);
        });
    });

    $(document).on('change', '#gs-composer-mode', refreshComposer);
    $(document).on('change', '.gs-ticket-priority', updatePrioritySaveState);

    $(document).on('click', '.gs-priority-save', function () {
        const $button = $(this);
        if ($button.prop('hidden') || $('#gs-composer-mode').val() === 'note') {
            return;
        }

        setBusy($button, true);
        ajax('guru_support_priority', {
            ticket: $button.data('ticket'),
            priority: ticketPriority()
        }).done(function (res) {
            if (!res.success) {
                notice((res.data && res.data.message) || 'Ticket priority could not be saved.', false);
                return;
            }

            markPrioritySaved(res.data.priority || ticketPriority());
            if (res.data.stateHtml) {
                $('.gs-ticket-state').replaceWith(res.data.stateHtml);
            }
            notice(res.data.message || 'Ticket priority saved.', true);
        }).fail(function () {
            notice('Ticket priority could not be saved.', false);
        }).always(function () {
            setBusy($button, false);
            updatePrioritySaveState();
        });
    });

    $(document).on('input change keyup', '#gs-agent-reply', updateCloseActionState);

    $(document).on('click', '#wp-gs-agent-reply-wrap .wp-switch-editor', function () {
        window.setTimeout(updateCloseActionState, 0);
    });

    function ticketPriority() {
        return $('.gs-ticket-priority').val() || 'normal';
    }

    function updatePrioritySaveState() {
        const $priority = $('.gs-ticket-priority');
        const $save = $('.gs-priority-save');
        if (!$priority.length || !$save.length) {
            return;
        }

        const replyMode = $('#gs-composer-mode').val() !== 'note';
        const saved = String($priority.attr('data-saved-priority') || 'normal');
        $save.prop('hidden', !replyMode || String($priority.val() || 'normal') === saved);
    }

    function markPrioritySaved(priority) {
        const $priority = $('.gs-ticket-priority');
        if (!$priority.length) {
            return;
        }

        $priority.attr('data-saved-priority', priority || ticketPriority());
        updatePrioritySaveState();
    }

    function submitComposer($button, closeAfterSend) {
        const mode = closeAfterSend ? 'reply' : ($('#gs-composer-mode').val() === 'note' ? 'note' : 'reply');
        const $busy = mode === 'reply'
            ? $('.gs-reply-card .gs-composer-submit, .gs-reply-card .gs-send-reply-close')
            : $button;

        if ($busy.filter(':disabled').length) {
            return;
        }

        $busy.each(function () {
            setBusy($(this), true);
        });
        composerNotice('', true);

        function finishBusy() {
            $busy.each(function () {
                setBusy($(this), false);
            });
            updateCloseActionState();
        }

        function buildRequest() {
            const fd = new FormData();
            const body = editorValue('gs-agent-reply');
            const frontendAgent = parseInt(cfg.frontendAgent || 0, 10) === 1;

            fd.append('ticket', $button.data('ticket'));
            if (frontendAgent) {
                fd.append('body_b64', encodeReplyBody(body));
            } else {
                fd.append('body', body);
            }
            fd.append('inline_token', cfg.inlineToken || '');
            fd.append('status', closeAfterSend ? 'closed' : ($('#gs-composer-status').val() || (mode === 'note' ? $('.gs-reply-card').attr('data-current-status') : 'awaiting_reply')));
            fd.append('priority', ticketPriority());

            if (mode === 'reply') {
                $('.gs-cc-list .gs-cc-checkbox:checked').each(function () {
                    fd.append('cc[]', $(this).val());
                });
            }

            if (closeAfterSend) {
                fd.append('close', '1');
            }

            const input = document.getElementById('gs-agent-attachments');
            if (mode === 'reply' && input && input.files) {
                Array.from(input.files).forEach(function (file) {
                    fd.append('attachments[]', file);
                });
            }

            return {
                data: fd,
                input: input
            };
        }

        function sendRequest(retried) {
            const request = buildRequest();

            ajax(mode === 'note' ? 'guru_support_note' : 'guru_support_reply', request.data, true).done(function (res) {
                if (!res.success) {
                    composerNotice((res.data && res.data.message) || (mode === 'note' ? 'Note could not be saved.' : 'Reply failed.'), false);
                    finishBusy();
                    return;
                }

                composerNotice(res.data.message, true);
                updateMenuBadge(res.data.newCount);
                markPrioritySaved(ticketPriority());

                if (mode === 'reply') {
                    clearEditor('gs-agent-reply');
                    if (request.input) {
                        request.input.value = '';
                    }
                    finishBusy();
                    loadTab('tickets', ticketReturnQueue() || {}, true, true, false, true, res.data.message);
                    return;
                }

                $('.gs-thread').append(res.data.html);
                clearEditor('gs-agent-reply');
                if (request.input) {
                    request.input.value = '';
                }
                updateTicketViewState(res.data);
                refreshComposer();
                finishBusy();
            }).fail(function (xhr) {
                const frontendAgent = parseInt(cfg.frontendAgent || 0, 10) === 1;

                const reachedWordPress = xhr && xhr.getResponseHeader
                    ? xhr.getResponseHeader('X-Guru-Support-Desk')
                    : '';

                if (frontendAgent && !retried && xhr && xhr.status === 403 && reachedWordPress) {
                    composerNotice('Refreshing Support Desk security token...', true);

                    refreshSecurityTokens().done(function () {
                        composerNotice('', true);
                        sendRequest(true);
                    }).fail(function () {
                        composerNotice('Your Support Desk security token could not be refreshed. Reload the page and try again.', false);
                        finishBusy();
                    });
                    return;
                }

                composerNotice(
                    requestErrorMessage(xhr, mode === 'note' ? 'Note could not be saved.' : 'Reply failed.'),
                    false
                );
                finishBusy();
            });
        }

        flushInlineImages('gs-agent-reply').done(function () {
            sendRequest(false);
        }).fail(function (message) {
            composerNotice(message || cfg.uploadImageFailed || 'The pasted image could not be uploaded.', false);
            finishBusy();
        });
    }

    $(document).on('click', '.gs-composer-submit', function () {
        submitComposer($(this), false);
    });

    $(document).on('click', '.gs-send-reply-close', function () {
        if ($('#gs-composer-mode').val() !== 'reply') {
            return;
        }
        submitComposer($(this), true);
    });

    $(document).on('click', '.gs-reopen-ticket', function () {
        const $button = $(this);
        const ticket = $button.data('ticket');

        setBusy($button, true);
        ajax('guru_support_reopen', {
            ticket: ticket,
            priority: ticketPriority()
        }).done(function (res) {
            if (!res.success) {
                notice((res.data && res.data.message) || 'Ticket could not be reopened.', false);
                return;
            }

            notice(res.data.message, true);
            updateMenuBadge(res.data.newCount);
            markPrioritySaved(ticketPriority());
            loadTab('tickets', {ticket: ticket}, true, true);
        }).fail(function () {
            notice('Ticket could not be reopened.', false);
        }).always(function () {
            setBusy($button, false);
        });
    });

    $(document).on('click', '.gs-close-ticket', function () {
        const $button = $(this);

        if (replyHasContent()) {
            updateCloseActionState();
            notice(cfg.closeDisabledWithReply || 'Send or clear the reply before closing the ticket.', false);
            return;
        }

        confirmAction(
            cfg.confirmClose,
            cfg.confirmCloseLabel || 'Close & Notify',
            false,
            function () {
                setBusy($button, true);
                ajax('guru_support_status', {
                    ticket: $button.data('ticket'),
                    status: 'closed',
                    priority: ticketPriority()
                }).done(function (res) {
                    if (!res.success) {
                        notice((res.data && res.data.message) || 'Ticket could not be closed.', false);
                        return;
                    }

                    notice(res.data.message, true);
                    updateMenuBadge(res.data.newCount);
                    markPrioritySaved(ticketPriority());
                    loadTab('tickets', {filter: 'working'}, true, true);
                }).fail(function () {
                    notice('Ticket could not be closed.', false);
                }).always(function () {
                    setBusy($button, false);
                });
            }
        );
    });

    $(document).on('click', '.gs-close-no-reply', function () {
        const $button = $(this);

        if (replyHasContent()) {
            updateCloseActionState();
            notice(cfg.closeNoReplyDisabled || 'Clear the reply before closing without a reply.', false);
            return;
        }

        confirmAction(
            cfg.confirmCloseNoReply,
            cfg.confirmCloseNoReplyLabel || 'Close Without Email',
            false,
            function () {
                setBusy($button, true);
                ajax('guru_support_close_no_response', {
                    ticket: $button.data('ticket'),
                    priority: ticketPriority()
                }).done(function (res) {
                    if (!res.success) {
                        notice((res.data && res.data.message) || 'Ticket could not be closed.', false);
                        return;
                    }

                    notice(res.data.message, true);
                    updateMenuBadge(res.data.newCount);
                    markPrioritySaved(ticketPriority());
                    loadTab('tickets', {filter: 'working'}, true, true);
                }).fail(function () {
                    notice('Ticket could not be closed.', false);
                }).always(function () {
                    setBusy($button, false);
                    updateCloseActionState();
                });
            }
        );
    });

    $(document).on('focus', '.gs-ticket-status', function () {
        $(this).data('previous', $(this).val());
    });


    $(document).on('click', '.gs-edit-ticket-subject', function () {
        const $wrap = $(this).closest('.gs-ticket-subject-wrap');
        $wrap.find('h2').prop('hidden', true);
        $wrap.find('.gs-ticket-subject-editor').prop('hidden', false);
        $wrap.find('.gs-ticket-subject-input').trigger('focus').trigger('select');
    });

    function cancelTicketSubjectEdit($wrap) {
        $wrap.find('.gs-ticket-subject-input').val($wrap.find('.gs-ticket-subject-text').text());
        $wrap.find('.gs-ticket-subject-editor').prop('hidden', true);
        $wrap.find('h2').prop('hidden', false);
    }

    $(document).on('click', '.gs-cancel-ticket-subject', function () {
        cancelTicketSubjectEdit($(this).closest('.gs-ticket-subject-wrap'));
    });

    $(document).on('click', '.gs-save-ticket-subject', function () {
        const $button = $(this);
        const $wrap = $button.closest('.gs-ticket-subject-wrap');
        const $input = $wrap.find('.gs-ticket-subject-input');
        const subject = $.trim($input.val());

        if (!subject) {
            notice('Enter a ticket subject.', false);
            $input.trigger('focus');
            return;
        }

        setBusy($button, true);
        ajax('guru_support_subject', {
            ticket: $wrap.data('ticket'),
            subject: subject
        }).done(function (res) {
            if (!res.success) {
                notice((res.data && res.data.message) || 'Ticket subject could not be saved.', false);
                return;
            }

            const savedSubject = String(res.data.subject || subject);
            $wrap.find('.gs-ticket-subject-text').text(savedSubject);
            $input.val(savedSubject);
            cancelTicketSubjectEdit($wrap);
            notice(res.data.message || 'Ticket subject saved.', true);
        }).fail(function () {
            notice('Ticket subject could not be saved.', false);
        }).always(function () {
            setBusy($button, false);
        });
    });

    $(document).on('keydown', '.gs-ticket-subject-input', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            $(this).closest('.gs-ticket-subject-editor').find('.gs-save-ticket-subject').trigger('click');
        } else if (e.key === 'Escape') {
            e.preventDefault();
            cancelTicketSubjectEdit($(this).closest('.gs-ticket-subject-wrap'));
        }
    });

    $(document).on('change', '.gs-ticket-status', function () {
        const $select = $(this);
        const previous = $select.data('previous') || 'open';

        ajax('guru_support_status', {
            ticket: $select.data('ticket'),
            status: $select.val()
        }).done(function (res) {
            if (res.success) {
                notice(res.data.message, true);
                updateMenuBadge(res.data.newCount);
                updateTicketViewState(res.data);
                refreshComposer();
            } else {
                $select.val(previous);
                notice((res.data && res.data.message) || 'Status update failed.', false);
            }
        }).fail(function () {
            $select.val(previous);
            notice('Status update failed.', false);
        });
    });

    $(document).on('focus', '.gs-ticket-agent', function () {
        $(this).data('previous', $(this).val());
    });

    function syncAgentSelectAvatar($select) {
        const $wrap = $select.closest('.gs-agent-select-wrap');
        const $avatar = $wrap.find('.gs-agent-select-avatar').first();
        const avatar = String($select.find('option:selected').attr('data-avatar') || '');

        if (!$avatar.length) {
            return;
        }

        $avatar.attr('src', avatar).prop('hidden', !avatar);
    }

    $(document).on('change', '.gs-agent-avatar-select, .gs-customer-agent', function () {
        syncAgentSelectAvatar($(this));
    });

    $(document).on('change', '.gs-ticket-agent', function () {
        const $select = $(this);
        const previous = String($select.data('previous') || '');
        syncAgentSelectAvatar($select);

        $select.prop('disabled', true);
        ajax('guru_support_assign', {
            ticket: $select.data('ticket'),
            agent: $select.val()
        }).done(function (res) {
            if (!res.success) {
                $select.val(previous);
                syncAgentSelectAvatar($select);
                notice((res.data && res.data.message) || 'Agent update failed.', false);
                return;
            }

            $select.data('previous', $select.val());
            notice((res.data && res.data.message) || 'Agent updated.', true);
        }).fail(function () {
            $select.val(previous);
            syncAgentSelectAvatar($select);
            notice('Agent update failed.', false);
        }).always(function () {
            $select.prop('disabled', false);
        });
    });

    $(document).on('change', '.gs-ticket-select-all', function () {
        $content.find('.gs-ticket-select').prop('checked', this.checked);
        updateBulkSelection();
    });

    $(document).on('change', '.gs-ticket-select', updateBulkSelection);

    $(document).on('click', '.gs-bulk-close-selected', function () {
        const $button = $(this);
        const tickets = selectedTicketIds();
        const filter = String($content.find('.gs-ticket-table').data('filter') || 'working');
        if (!tickets.length) {
            updateBulkSelection();
            return;
        }

        confirmAction(
            countMessage(cfg.confirmBulkCloseOne, cfg.confirmBulkCloseMany, tickets.length),
            cfg.confirmBulkCloseLabel || 'Close',
            false,
            function () {
                setBusy($button, true);
                ajax('guru_support_bulk_close', {tickets: tickets}).done(function (res) {
                    if (!res.success) {
                        notice((res.data && res.data.message) || 'Selected tickets could not be closed.', false);
                        if (res.data && typeof res.data.newCount !== 'undefined') {
                            updateMenuBadge(res.data.newCount);
                        }
                        reloadBulkTickets(filter, false);
                        return;
                    }
                    notice(res.data.message, true);
                    updateMenuBadge(res.data.newCount);
                    reloadBulkTickets(filter, false);
                }).fail(function () {
                    notice('Selected tickets could not be closed.', false);
                }).always(function () {
                    setBusy($button, false);
                    updateBulkSelection();
                });
            }
        );
    });

    $(document).on('click', '.gs-bulk-reopen-selected', function () {
        const $button = $(this);
        const tickets = selectedTicketIds();
        const filter = String($content.find('.gs-ticket-table').data('filter') || 'closed');

        if (!tickets.length) {
            updateBulkSelection();
            return;
        }

        setBusy($button, true);
        ajax('guru_support_bulk_reopen', {tickets: tickets}).done(function (res) {
            if (!res.success) {
                notice((res.data && res.data.message) || 'Selected tickets could not be reopened.', false);
                return;
            }

            notice(res.data.message, true);
            updateMenuBadge(res.data.newCount);
            reloadBulkTickets(filter, false);
        }).fail(function () {
            notice('Selected tickets could not be reopened.', false);
        }).always(function () {
            setBusy($button, false);
            updateBulkSelection();
        });
    });

    $(document).on('click', '.gs-bulk-trash-selected', function () {
        const $button = $(this);
        const tickets = selectedTicketIds();
        const filter = String($content.find('.gs-ticket-table').data('filter') || 'closed');
        if (!tickets.length) {
            updateBulkSelection();
            return;
        }

        confirmAction(
            countMessage(cfg.confirmBulkTrashOne, cfg.confirmBulkTrashMany, tickets.length),
            cfg.confirmBulkTrashLabel || 'Move to Trash',
            false,
            function () {
                setBusy($button, true);
                ajax('guru_support_bulk_trash', {tickets: tickets}).done(function (res) {
                    if (!res.success) {
                        notice((res.data && res.data.message) || 'Selected tickets could not be moved to Trash.', false);
                        return;
                    }
                    notice(res.data.message, true);
                    updateMenuBadge(res.data.newCount);
                    reloadBulkTickets(filter, false);
                }).fail(function () {
                    notice('Selected tickets could not be moved to Trash.', false);
                }).always(function () {
                    setBusy($button, false);
                    updateBulkSelection();
                });
            }
        );
    });

    $(document).on('click', '.gs-bulk-delete-selected', function () {
        const $button = $(this);
        const tickets = selectedTicketIds();
        if (!tickets.length) {
            updateBulkSelection();
            return;
        }

        confirmAction(
            countMessage(cfg.confirmBulkDeleteOne, cfg.confirmBulkDeleteMany, tickets.length),
            cfg.confirmBulkDeleteLabel || 'Delete Selected',
            true,
            function () {
                setBusy($button, true);
                ajax('guru_support_bulk_delete', {tickets: tickets}).done(function (res) {
                    if (!res.success) {
                        notice((res.data && res.data.message) || 'Selected tickets could not be deleted.', false);
                        return;
                    }
                    notice(res.data.message, true);
                    updateMenuBadge(res.data.newCount);
                    reloadBulkTickets('trash', false);
                }).fail(function () {
                    notice('Selected tickets could not be deleted.', false);
                }).always(function () {
                    setBusy($button, false);
                    updateBulkSelection();
                });
            }
        );
    });

    $(document).on('click', '.gs-empty-trash', function () {
        const $button = $(this);
        const count = parseInt($button.data('count') || 0, 10);
        if (!count) {
            return;
        }

        confirmAction(
            countMessage(cfg.confirmEmptyTrashOne, cfg.confirmEmptyTrashMany, count),
            cfg.confirmEmptyTrashLabel || 'Empty Trash',
            true,
            function () {
                setBusy($button, true);
                ajax('guru_support_empty_trash', {}).done(function (res) {
                    if (!res.success) {
                        notice((res.data && res.data.message) || 'Trash could not be emptied.', false);
                        return;
                    }
                    notice(res.data.message, true);
                    updateMenuBadge(res.data.newCount);
                    reloadBulkTickets('trash', true);
                }).fail(function () {
                    notice('Trash could not be emptied.', false);
                }).always(function () {
                    setBusy($button, false);
                });
            }
        );
    });


    let mergeSearchTimer = null;
    let mergeSearchRequest = null;
    let mergeSubmitting = false;

    function mergeError(message) {
        const $modal = $('#gs-merge-modal');
        let $error = $modal.find('.gs-merge-error');
        if (!$error.length) {
            $error = $('<p>', {class: 'gs-merge-error', role: 'alert'}).insertBefore($modal.find('.gs-merge-actions'));
        }
        $error.text(message).prop('hidden', false);
    }

    function clearMergeError() {
        $('#gs-merge-modal .gs-merge-error').text('').prop('hidden', true);
    }

    function closeMergeModal() {
        if (mergeSubmitting) return;
        clearMergeError();
        window.clearTimeout(mergeSearchTimer);
        mergeSearchTimer = null;
        if (mergeSearchRequest && mergeSearchRequest.readyState !== 4) {
            mergeSearchRequest.abort();
        }
        mergeSearchRequest = null;
        $('#gs-merge-modal').prop('hidden', true).attr('aria-hidden', 'true');
        $('body').removeClass('gs-confirm-open');
    }

    function renderMergeCandidates(items) {
        const $results = $('#gs-merge-modal .gs-merge-results').empty();

        if (!items || !items.length) {
            $('<p>', {
                class: 'gs-merge-empty',
                text: cfg.mergeNoResults || 'No eligible tickets found for this customer.'
            }).appendTo($results);
            return;
        }

        items.forEach(function (item) {
            const $row = $('<a>', {
                href: '#',
                class: 'gs-merge-candidate',
                'data-ticket': item.id,
                'data-ticket-number': item.ticketNumber,
                'data-ticket-subject': item.subject
            });
            $('<span>', {
                class: 'gs-merge-candidate-title',
                text: item.ticketNumber + ' - ' + item.subject
            }).appendTo($row);
            $('<small>', {
                text: [item.status, item.priority, item.lastActivity].filter(Boolean).join(' | ')
            }).appendTo($row);
            $results.append($row);
        });
    }

    function loadMergeCandidates(immediate) {
        const $modal = $('#gs-merge-modal');
        const $results = $modal.find('.gs-merge-results');
        if (!$modal.length || !$results.length) {
            return;
        }

        window.clearTimeout(mergeSearchTimer);
        if (mergeSearchRequest && mergeSearchRequest.readyState !== 4) {
            mergeSearchRequest.abort();
        }

        const run = function () {
            $results.html('<p class="gs-merge-loading">Loading...</p>');
            const requestCandidates = function (retried) {
                mergeSearchRequest = ajax('guru_support_merge_candidates', {
                    ticket: $results.data('source-ticket'),
                    search: $modal.find('.gs-merge-search').val() || ''
                }).done(function (res) {
                    if (!res.success) {
                        $results.empty().append($('<p>', {
                            class: 'gs-merge-empty',
                            text: (res.data && res.data.message) || (cfg.mergeNoResults || 'No eligible tickets found for this customer.')
                        }));
                        return;
                    }
                    renderMergeCandidates((res.data && res.data.items) || []);
                }).fail(function (xhr, status) {
                    if (status === 'abort') {
                        return;
                    }
                    // WordPress uses -1/403 for an expired AJAX nonce. Refresh only once.
                    if (!retried && xhr && xhr.status === 403 && String(xhr.responseText || '').trim() === '-1') {
                        refreshSecurityTokens().done(function () {
                            if ($modal.is(':visible')) {
                                requestCandidates(true);
                            }
                        }).fail(function () {
                            $results.empty().append($('<p>', {
                                class: 'gs-merge-empty',
                                text: 'The session expired. Reload the Support Desk page and try again.'
                            }));
                        });
                        return;
                    }
                    $results.empty().append($('<p>', {
                        class: 'gs-merge-empty',
                        text: requestErrorMessage(xhr, 'Could not load merge candidates.')
                    }));
                }).always(function () {
                    mergeSearchRequest = null;
                });
            };
            requestCandidates(false);
        };

        if (immediate) {
            run();
        } else {
            mergeSearchTimer = window.setTimeout(run, 250);
        }
    }

    function resetMergeModalToList() {
        clearMergeError();
        const $modal = $('#gs-merge-modal');
        $modal.find('#gs-merge-title').text(cfg.mergeTitle || 'Merge Ticket');
        $modal.find('.gs-merge-intro').prop('hidden', false);
        $modal.find('.gs-merge-search').prop('hidden', false);
        $modal.find('.gs-merge-results').prop('hidden', false);
        $modal.find('.gs-merge-direction').prop('hidden', true).empty();
        $modal.find('.gs-merge-actions').empty().append(
            $('<button>', {
                type: 'button',
                class: 'button gs-merge-cancel',
                text: cfg.mergeCancelLabel || 'Cancel'
            })
        );
    }

    function openMergeModal() {
        const $modal = $('#gs-merge-modal');
        if (!$modal.length) {
            return;
        }

        resetMergeModalToList();
        $modal.find('.gs-merge-search').val('');
        $modal.prop('hidden', false).attr('aria-hidden', 'false');
        $('body').addClass('gs-confirm-open');
        loadMergeCandidates(true);
        window.setTimeout(function () {
            $modal.find('.gs-merge-search').trigger('focus');
        }, 0);
    }

    $(document).on('click', '.gs-merge-ticket', function () {
        if (composerHasUnsavedChanges()) {
            confirmUnsavedChanges(function () {
                clearEditor('gs-agent-reply');
                const input = document.getElementById('gs-agent-attachments');
                if (input) {
                    input.value = '';
                }
                openMergeModal();
            });
            return;
        }
        openMergeModal();
    });

    $(document).on('input', '#gs-merge-modal .gs-merge-search', function () {
        loadMergeCandidates(false);
    });

    $(document).on('click', '.gs-merge-cancel', closeMergeModal);

    $(document).on('click', '#gs-merge-modal', function (e) {
        if (e.target === this) {
            closeMergeModal();
        }
    });

    $(document).on('keydown', function (e) {
        const $modal = $('#gs-merge-modal');
        if (e.key === 'Escape' && $modal.length && !$modal.prop('hidden')) {
            e.preventDefault();
            closeMergeModal();
        }
    });


    function mergeFormat(template, first, second) {
        return String(template || '')
            .replace(/%1\$s/g, first)
            .replace(/%2\$s/g, second)
            .replace(/%s/, first);
    }

    function updateMergeDirectionSummary() {
        const $modal = $('#gs-merge-modal');
        const $direction = $modal.find('input[name="gs-merge-direction"]:checked');
        const sourceNumber = String($direction.data('source-number') || '');
        const destinationNumber = String($direction.data('destination-number') || '');
        const template = cfg.mergeFinalMessage || '%1$s will be merged into %2$s. %2$s will remain the main ticket. This cannot be undone.';
        $modal.find('.gs-merge-final-summary').text(mergeFormat(template, sourceNumber, destinationNumber));
    }

    function showMergeDirection($candidate) {
        clearMergeError();
        const $modal = $('#gs-merge-modal');
        const $results = $modal.find('.gs-merge-results');
        const currentId = parseInt($results.data('source-ticket') || 0, 10);
        const currentNumber = String($results.data('source-number') || '');
        const currentSubject = String($results.data('source-subject') || '');
        const selectedId = parseInt($candidate.data('ticket') || 0, 10);
        const selectedNumber = String($candidate.data('ticket-number') || '');
        const selectedSubject = String($candidate.data('ticket-subject') || '');
        const $direction = $modal.find('.gs-merge-direction').empty();

        $modal.find('#gs-merge-title').text(cfg.mergeDirectionTitle || 'Which ticket should remain as the main ticket?');
        $modal.find('.gs-merge-intro, .gs-merge-search, .gs-merge-results').prop('hidden', true);

        function directionOption(value, keepId, keepNumber, keepSubject, sourceId, sourceNumber, checked) {
            const $label = $('<label>', {class: 'gs-merge-direction-option'});
            $('<input>', {
                type: 'radio',
                name: 'gs-merge-direction',
                value: value,
                checked: checked
            })
                .attr('data-source-id', sourceId)
                .attr('data-source-number', sourceNumber)
                .attr('data-destination-id', keepId)
                .attr('data-destination-number', keepNumber)
                .appendTo($label);

            const $copy = $('<span>', {class: 'gs-merge-direction-copy'}).appendTo($label);
            $('<strong>', {
                text: mergeFormat(cfg.mergeKeepLabel || 'Keep %s', keepNumber)
            }).appendTo($copy);
            if (keepSubject) {
                $('<small>', {text: keepSubject}).appendTo($copy);
            }
            $('<span>', {
                class: 'gs-merge-direction-detail',
                text: mergeFormat(cfg.mergeIntoLabel || 'Merge %1$s into %2$s', sourceNumber, keepNumber)
            }).appendTo($copy);

            return $label;
        }

        $direction.append(
            directionOption(
                'current-into-selected',
                selectedId,
                selectedNumber,
                selectedSubject,
                currentId,
                currentNumber,
                false
            )
        );
        $direction.append(
            directionOption(
                'selected-into-current',
                currentId,
                currentNumber,
                currentSubject,
                selectedId,
                selectedNumber,
                true
            )
        );
        $('<p>', {class: 'gs-merge-final-summary'}).appendTo($direction);
        $direction.prop('hidden', false);

        const $actions = $modal.find('.gs-merge-actions').empty();
        $('<button>', {
            type: 'button',
            class: 'button gs-merge-back',
            text: cfg.mergeBackLabel || 'Back'
        }).appendTo($actions);
        $('<button>', {
            type: 'button',
            class: 'button gs-merge-cancel',
            text: cfg.mergeCancelLabel || 'Cancel'
        }).appendTo($actions);
        $('<button>', {
            type: 'button',
            class: 'button button-primary gs-merge-confirm',
            text: cfg.mergeConfirmLabel || 'Merge Tickets'
        }).appendTo($actions);

        updateMergeDirectionSummary();
        window.setTimeout(function () {
            $direction.find('input[name="gs-merge-direction"]:checked').trigger('focus');
        }, 0);
    }

    $(document).on('click', '.gs-merge-candidate', function (e) {
        e.preventDefault();
        showMergeDirection($(this));
    });

    $(document).on('change', 'input[name="gs-merge-direction"]', updateMergeDirectionSummary);

    $(document).on('click', '.gs-merge-back', function () {
        resetMergeModalToList();
        loadMergeCandidates(true);
    });

    $(document).on('click', '.gs-merge-confirm', function () {
        if (mergeSubmitting) return;
        const $button = $(this);
        const $modal = $('#gs-merge-modal');
        const $direction = $modal.find('input[name="gs-merge-direction"]:checked');
        const sourceId = parseInt($direction.attr('data-source-id') || 0, 10);
        const destinationId = parseInt($direction.attr('data-destination-id') || 0, 10);

        clearMergeError();
        if (!sourceId || !destinationId || sourceId === destinationId) {
            mergeError(cfg.mergeDirectionRequired || 'Choose which ticket should remain as the main ticket.');
            return;
        }

        mergeSubmitting = true;
        setBusy($button, true);
        $modal.find('.gs-merge-back, .gs-merge-cancel, input[name="gs-merge-direction"]').prop('disabled', true);
        ajax('guru_support_merge', {
            source: sourceId,
            destination: destinationId
        }).done(function (res) {
            if (!res || !res.success || !res.data || !res.data.destination) {
                mergeError((res && res.data && res.data.message) || 'Tickets could not be merged. No changes were confirmed.');
                return;
            }

            mergeSubmitting = false;
            closeMergeModal();
            notice(res.data.message || 'Tickets merged.', true);
            updateMenuBadge(res.data.newCount);
            loadTab('tickets', {ticket: res.data.destination}, true, true, false, true);
        }).fail(function (xhr) {
            mergeError(requestErrorMessage(xhr, 'Tickets could not be merged. No changes were confirmed.'));
        }).always(function () {
            mergeSubmitting = false;
            setBusy($button, false);
            $modal.find('.gs-merge-back, .gs-merge-cancel, input[name="gs-merge-direction"]').prop('disabled', false);
        });
    });

    let forwardOpener = null;
    let forwardBusy = false;
    function closeForwardModal() {
        if (forwardBusy) return;
        $('#gs-forward-modal').prop('hidden', true).attr('aria-hidden', 'true');
        $('body').removeClass('gs-confirm-open');
        if (forwardOpener && document.contains(forwardOpener)) forwardOpener.focus();
        forwardOpener = null;
    }

    $(document).on('click', '.gs-forward-ticket', function () {
        forwardOpener = this;
        const $modal = $('#gs-forward-modal');
        $modal.data('ticket', $(this).data('ticket'));
        $modal.find('.gs-forward-recipient').val('');
        $modal.find('.gs-forward-error').prop('hidden', true).text('');
        $modal.prop('hidden', false).attr('aria-hidden', 'false');
        $('body').addClass('gs-confirm-open');
        $modal.find('.gs-forward-recipient').trigger('focus').trigger('select');
    });

    $(document).on('click', '.gs-forward-cancel', closeForwardModal);
    $(document).on('keydown', '#gs-forward-modal', function (event) {
        if (event.key === 'Escape') { event.preventDefault(); closeForwardModal(); }
        if (event.key === 'Enter' && event.target.id === 'gs-forward-recipient') {
            event.preventDefault();
            $(this).find('.gs-forward-submit').trigger('click');
        }
        if (event.key === 'Tab') {
            const $focusable = $(this).find('.gs-forward-recipient, .gs-forward-cancel, .gs-forward-submit');
            const first = $focusable[0], last = $focusable[$focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        }
    });

    $(document).on('click', '.gs-forward-submit', function () {
        if (forwardBusy) return;
        const $modal = $('#gs-forward-modal');
        const email = String($modal.find('.gs-forward-recipient').val() || '').trim();
        const $error = $modal.find('.gs-forward-error');
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
            $error.text('Enter a valid email address.').prop('hidden', false);
            return;
        }
        $error.prop('hidden', true).text('');
        const $submit = $(this);
        forwardBusy = true;
        setBusy($submit, true);
        $submit.text('Forwarding…');
        $error.text('Sending ticket. Please wait…').prop('hidden', false);
        const payload = {action: 'guru_support_forward_ticket', nonce: cfg.nonce, ticket: $modal.data('ticket'), recipient: email};
        if (parseInt(cfg.frontendAgent || 0, 10) === 1) payload.frontend_agent = 1;
        const request = $.ajax({url: cfg.ajaxUrl, method: 'POST', data: payload, dataType: 'json', timeout: 45000});
        request
            .done(function (res) {
                if (res && res.success) {
                    const $opener = $(forwardOpener);
                    forwardBusy = false;
                    closeForwardModal();
                    inlineStatus($opener, 'success', 'Forwarded');
                } else {
                    $error.text(res && res.data && res.data.message ? res.data.message : 'Forward failed.').prop('hidden', false);
                }
            }).fail(function (xhr) {
                const message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
                const detail = xhr.statusText === 'timeout'
                    ? 'The forwarding request timed out. Delivery status is unknown. Check Sent mail before trying again to avoid duplicates.'
                    : (message || 'Forward failed (HTTP ' + xhr.status + ').');
                $error.text(detail).prop('hidden', false);
            }).always(function () {
                forwardBusy = false;
                setBusy($submit, false);
                $submit.text('Forward');
            });
    });

    $(document).on('click', '.gs-trash-ticket', function () {
        const ticket = $(this).data('ticket');
        confirmAction(
            cfg.confirmTrash,
            cfg.confirmTrashLabel || 'Move to Trash',
            false,
            function () {
                ajax('guru_support_trash', {ticket: ticket, priority: ticketPriority()}).done(function (res) {
                    if (res.success) {
                        notice(res.data.message, true);
                        updateMenuBadge(res.data.newCount);
                        markPrioritySaved(ticketPriority());
                        loadTab('tickets', {}, true, true);
                    } else {
                        notice((res.data && res.data.message) || 'Could not trash ticket.', false);
                    }
                });
            }
        );
    });

    $(document).on('click', '.gs-restore-ticket', function () {
        const ticket = $(this).data('ticket');
        ajax('guru_support_restore', {ticket: ticket}).done(function (res) {
            if (res.success) {
                notice(res.data.message, true);
                updateMenuBadge(res.data.newCount);
                loadTab('tickets', {filter: 'trash'}, true, true);
            } else {
                notice((res.data && res.data.message) || 'Could not restore ticket.', false);
            }
        });
    });

    $(document).on('click', '.gs-delete-ticket', function () {
        const ticket = $(this).data('ticket');
        confirmAction(
            cfg.confirmDelete,
            cfg.confirmDeleteLabel || 'Delete Permanently',
            true,
            function () {
                ajax('guru_support_delete', {ticket: ticket}).done(function (res) {
                    if (res.success) {
                        notice(res.data.message, true);
                        updateMenuBadge(res.data.newCount);
                        loadTab('tickets', {filter: 'trash'}, true, true);
                    } else {
                        notice((res.data && res.data.message) || 'Could not delete ticket.', false);
                    }
                });
            }
        );
    });

    $(document).on('click', '.gs-retry-message', function () {
        const $button = $(this);
        setBusy($button, true);
        ajax('guru_support_retry', {message: $button.data('message')}).done(function (res) {
            if (res.success) {
                notice(res.data.message, true);
                updateMenuBadge(res.data.newCount);
                $button.closest('.gs-send-failed').remove();
                updateTicketViewState(res.data);
                refreshComposer();
            } else {
                notice((res.data && res.data.message) || 'Retry failed.', false);
            }
        }).always(function () {
            setBusy($button, false);
        });
    });


    function hideCustomerLookup() {
        $('#gs-customer-lookup-results').prop('hidden', true).empty();
    }

    function setCustomerLookupLoading(loading) {
        $('.gs-customer-lookup').toggleClass('is-loading', !!loading);
        $('#gs-add-ticket-customer-name').attr('aria-busy', loading ? 'true' : 'false');
    }

    function closeAddTicket(reset) {
        const $modal = $('#gs-add-ticket-modal');
        if (!$modal.length) {
            return;
        }
        window.clearTimeout(customerLookupTimer);
        customerLookupGeneration++;
        if (customerLookupRequest && customerLookupRequest.readyState !== 4) {
            customerLookupRequest.abort();
        }
        customerLookupRequest = null;
        setCustomerLookupLoading(false);
        $modal.prop('hidden', true);
        $('body').removeClass('gs-modal-open');
        hideCustomerLookup();

        if (reset) {
            const form = document.getElementById('gs-add-ticket-form');
            if (form) {
                form.reset();
            }
            clearEditor('gs-add-ticket-body');
        }
    }

    $(document).on('click', '.gs-add-ticket', function () {
        const $modal = $('#gs-add-ticket-modal');
        if (!$modal.length) {
            return;
        }

        if ($('.guru-support-agent-desk').length && !$modal.parent().hasClass('gs-agent-modal-root')) {
            let $root = $('#gs-agent-modal-root');
            if (!$root.length) {
                $root = $('<div>', {
                    id: 'gs-agent-modal-root',
                    class: 'guru-support-agent-desk gs-agent-modal-root'
                }).appendTo(document.body);
            }
            $modal.appendTo($root);
        }

        $modal.prop('hidden', false);
        $('body').addClass('gs-modal-open');
        initEditors();

        window.setTimeout(function () {
            $('#gs-add-ticket-customer-name').trigger('focus');
            $(window).trigger('resize');
        }, 0);
    });

    $(document).on('click', '[data-gs-modal-close]', function () {
        closeAddTicket(true);
    });

    $(document).on('keydown', function (e) {
        if (e.key === 'Escape' && !$('#gs-add-ticket-modal').prop('hidden')) {
            closeAddTicket(true);
        }
    });

    let customerLookupTimer = null;
    let customerLookupRequest = null;
    let customerLookupGeneration = 0;

    $(document).on('input', '#gs-add-ticket-customer-name', function () {
        const term = $.trim($(this).val());
        const generation = ++customerLookupGeneration;
        window.clearTimeout(customerLookupTimer);

        if (customerLookupRequest && customerLookupRequest.readyState !== 4) {
            customerLookupRequest.abort();
        }
        customerLookupRequest = null;

        hideCustomerLookup();
        setCustomerLookupLoading(false);

        if (term.length < 2) {
            return;
        }

        setCustomerLookupLoading(true);

        customerLookupTimer = window.setTimeout(function () {
            if (generation !== customerLookupGeneration) {
                return;
            }

            const request = ajax('guru_support_customer_lookup', {term: term});
            customerLookupRequest = request;

            request.done(function (res) {
                if (generation !== customerLookupGeneration) {
                    return;
                }

                const $results = $('#gs-customer-lookup-results').empty();
                if (!res.success || !res.data.customers || !res.data.customers.length) {
                    hideCustomerLookup();
                    return;
                }

                res.data.customers.forEach(function (customer) {
                    $('<button>', {
                        type: 'button',
                        class: 'gs-customer-lookup-item',
                        role: 'option'
                    }).append(
                        $('<strong>').text(customer.name),
                        $('<small>').text(customer.email)
                    ).data('customer', customer).appendTo($results);
                });

                $results.prop('hidden', false);
            }).always(function () {
                if (generation === customerLookupGeneration) {
                    customerLookupRequest = null;
                    setCustomerLookupLoading(false);
                }
            });
        }, 250);
    });

    $(document).on('click', '.gs-customer-lookup-item', function () {
        const customer = $(this).data('customer') || {};
        customerLookupGeneration++;
        setCustomerLookupLoading(false);
        $('#gs-add-ticket-customer-name').val(customer.name || '');
        $('#gs-add-ticket-customer-email').val(customer.email || '');
        hideCustomerLookup();
    });

    $(document).on('submit', '#gs-add-ticket-form', function (e) {
        e.preventDefault();
        if ((inlineUploadCounts['gs-add-ticket-body'] || 0) > 0) {
            notice(cfg.waitForImages || 'Wait for pasted images to finish uploading before sending.', false);
            return;
        }
        const form = this;
        const fd = new FormData(form);
        fd.set('body', editorValue('gs-add-ticket-body'));
        fd.set('inline_token', cfg.inlineToken || '');
        const $button = $(form).find('button[type="submit"]');
        setBusy($button, true);

        ajax('guru_support_add_ticket', fd, true).done(function (res) {
            if (!res.success) {
                notice((res.data && res.data.message) || 'Ticket could not be created.', false);
                return;
            }
            closeAddTicket(true);
            notice(res.data.message, true);
            updateMenuBadge(res.data.newCount);
            loadTab('tickets', {ticket: res.data.ticket}, true);
        }).fail(function () {
            notice('Ticket could not be created.', false);
        }).always(function () {
            setBusy($button, false);
        });
    });

    $(document).on('input', '#gs-agent-lookup-input', function () {
        queueAgentLookup($(this).val() || '');
    });

    $(document).on('click', '.gs-agent-lookup-item', function () {
        const $item = $(this);
        const $form = $item.closest('#gs-agents-form');
        const label = $item.find('strong').text() || $item.data('login') || $item.data('email') || '';

        $form.find('input[name="new_agent_id"]').val($item.data('id') || 0);
        $form.find('#gs-agent-lookup-input').val(label);
        closeAgentLookupResults();
        setAgentLookupLoading(false);
        $form.find('button[type="submit"]').trigger('focus');
    });

    $(document).on('keydown', '#gs-agent-lookup-input', function (e) {
        if (e.key === 'Escape') {
            closeAgentLookupResults();
        }
    });

    $(document).on('click', function (e) {
        if (!$(e.target).closest('.gs-agent-lookup').length) {
            closeAgentLookupResults();
        }
    });

    $(document).on('submit', '#gs-agents-form', function (e) {
        e.preventDefault();
        const fd = new FormData(this);
        const $button = $(this).find('button[type="submit"]');
        setBusy($button, true);
        ajax('guru_support_agents', fd, true).done(function (res) {
            notice((res.data && res.data.message) || 'Could not save agents.', !!res.success);
            if (res.success) {
                loadTab('agents', {}, false);
            }
        }).always(function () {
            setBusy($button, false);
        });
    });

    let agentDisableState = null;

    function agentDisableMessage(count, name) {
        if (count === 1) {
            return String(cfg.disableAgentOne || '1 ticket is currently assigned to %s. Reassign it before disabling this agent.')
                .replace('%s', name);
        }

        return String(cfg.disableAgentMany || '%1$d tickets are currently assigned to %2$s. Reassign them before disabling this agent.')
            .replace('%1$d', count)
            .replace('%2$s', name);
    }

    function closeAgentDisableModal(recheck) {
        const $modal = $('#gs-agent-disable-modal');
        if (!$modal.length) {
            return;
        }

        if (recheck && agentDisableState && agentDisableState.checkbox) {
            $(agentDisableState.checkbox).prop('checked', true).prop('disabled', false);
        }

        $modal.prop('hidden', true).attr('aria-hidden', 'true');
        $('body').removeClass('gs-confirm-open');
        agentDisableState = null;
    }

    function openAgentDisableModal(agentId, ticketCount, mainAgent, checkbox) {
        const $checkbox = $(checkbox);
        const $row = $checkbox.closest('tr');
        const agentName = String($row.attr('data-agent-name') || '');
        const $modal = $('#gs-agent-disable-modal');
        const $destination = $('#gs-agent-disable-destination');

        if (!$modal.length || !$destination.length) {
            $checkbox.prop('checked', true);
            notice('Support Agent could not be disabled.', false);
            return;
        }

        agentDisableState = {
            agent: agentId,
            checkbox: checkbox
        };

        $destination.find('option').each(function () {
            const isCurrent = parseInt(this.value || 0, 10) === agentId;
            $(this).prop('disabled', isCurrent).prop('hidden', isCurrent);
        });
        $destination.val(String(mainAgent));

        $('#gs-agent-disable-message').text(agentDisableMessage(ticketCount, agentName));
        $modal.prop('hidden', false).attr('aria-hidden', 'false');
        $('body').addClass('gs-confirm-open');
        window.setTimeout(function () {
            $destination.trigger('focus');
        }, 0);
    }

    function disableAgent(agentId, destinationId, checkbox, confirmed) {
        const $checkbox = $(checkbox);
        $checkbox.prop('disabled', true);

        ajax('guru_support_agent_disable', {
            agent: agentId,
            destination: destinationId || 0,
            confirmed: confirmed ? 1 : 0
        }).done(function (res) {
            if (!res.success) {
                $checkbox.prop('checked', true);
                notice((res.data && res.data.message) || 'Support Agent could not be disabled.', false);
                return;
            }

            if (res.data && res.data.needsReassignment) {
                openAgentDisableModal(
                    agentId,
                    parseInt(res.data.tickets || 0, 10),
                    parseInt(res.data.mainAgent || 0, 10),
                    checkbox
                );
                return;
            }

            notice((res.data && res.data.message) || 'Support Agent disabled.', true);
            closeAgentDisableModal(false);
            loadTab('agents', {}, false);
        }).fail(function () {
            $checkbox.prop('checked', true);
            notice('Support Agent could not be disabled.', false);
        }).always(function () {
            if (
                $checkbox.closest('body').length &&
                (!agentDisableState || agentDisableState.checkbox !== checkbox)
            ) {
                $checkbox.prop('disabled', false);
            }
        });
    }

    $(document).on('change', '.gs-agent-view', function () {
        const $select = $(this);
        const previous = String($select.data('previous') || $select.find('option:selected').data('previous') || '');
        const oldValue = previous || ($select.val() === 'all' ? 'assigned' : 'all');
        const newValue = $select.val();

        $select.prop('disabled', true);
        ajax('guru_support_agent_view', {
            agent: $select.data('agent'),
            view: newValue
        }).done(function (res) {
            if (!res.success) {
                $select.val(oldValue);
                notice((res.data && res.data.message) || 'Agent View could not be updated.', false);
                return;
            }

            $select.data('previous', res.data.view || newValue);
            notice((res.data && res.data.message) || 'Agent View updated.', true);
        }).fail(function () {
            $select.val(oldValue);
            notice('Agent View could not be updated.', false);
        }).always(function () {
            $select.prop('disabled', false);
        });
    });

    $(document).on('focus', '.gs-agent-view', function () {
        $(this).data('previous', $(this).val());
    });

    $(document).on('change', '.gs-agent-role', function () {
        const $select = $(this);
        const previous = String($select.data('previous') || '');
        const role = $select.val();

        $select.prop('disabled', true);
        ajax('guru_support_agent_role', {
            agent: $select.data('agent'),
            role: role
        }).done(function (res) {
            if (!res.success) {
                $select.val(previous);
                notice((res.data && res.data.message) || 'Support Agent role could not be updated.', false);
                return;
            }

            notice((res.data && res.data.message) || 'Support Agent role updated.', true);
            loadTab('agents', {}, false);
        }).fail(function () {
            $select.val(previous);
            notice('Support Agent role could not be updated.', false);
        }).always(function () {
            $select.prop('disabled', false);
        });
    });

    $(document).on('change', '.gs-agent-enabled', function () {
        const checkbox = this;
        const $checkbox = $(checkbox);
        const agentId = parseInt($checkbox.data('agent') || 0, 10);
        const mainAgent = parseInt($('.gs-agents-table').attr('data-main-agent') || 0, 10);

        if ($checkbox.prop('checked') || !agentId) {
            return;
        }

        if (agentId === mainAgent) {
            $checkbox.prop('checked', true);
            notice('Choose another Main Agent before disabling the current Main Agent.', false);
            return;
        }

        disableAgent(agentId, 0, checkbox, false);
    });

    $(document).on('click', '.gs-agent-disable-cancel', function () {
        closeAgentDisableModal(true);
    });

    $(document).on('click', '.gs-agent-disable-confirm', function () {
        if (!agentDisableState) {
            return;
        }

        const destination = parseInt($('#gs-agent-disable-destination').val() || 0, 10);
        if (!destination) {
            notice('Choose an agent to receive the assigned tickets.', false);
            return;
        }

        disableAgent(agentDisableState.agent, destination, agentDisableState.checkbox, true);
    });

    $(document).on('change', '.gs-customer-agent', function () {
        const $select = $(this);
        syncAgentSelectAvatar($select);
        ajax('guru_support_customer_agent', {
            user: $select.data('user'),
            agent: $select.val()
        }).done(function (res) {
            notice((res.data && res.data.message) || 'Could not update customer.', !!res.success);
        });
    });

    function formValues($form) {
        const data = {};

        $form.serializeArray().forEach(function (field) {
            data[field.name] = field.value;
        });

        return data;
    }

    $(document).on('submit', '#gs-email-form', function (e) {
        e.preventDefault();
        const $form = $(this);
        const data = formValues($form);
        data.email_header = editorValue('gs-email-header');
        data.email_footer = editorValue('gs-email-footer');
        const $button = $form.find('button[type="submit"]');

        setBusy($button, true);
        inlineStatus($button, 'busy');

        ajax('guru_support_email_settings', data).done(function (res) {
            if (res.success) {
                inlineStatus($button, 'success', 'Saved');
            } else {
                inlineStatus($button, 'error', (res.data && res.data.message) || 'Could not save email settings.');
            }
        }).fail(function (xhr) {
            inlineStatus($button, 'error', requestErrorMessage(xhr, 'Could not save email settings.'));
        }).always(function () {
            setBusy($button, false);
        });
    });

    $(document).on('submit', '#gs-settings-form', function (e) {
        e.preventDefault();
        const $form = $(this);
        const $button = $form.find('button[type="submit"]');

        setBusy($button, true);
        inlineStatus($button, 'busy');

        ajax('guru_support_general_settings', formValues($form)).done(function (res) {
            if (res.success) {
                inlineStatus($button, 'success', 'Saved');
                refreshMailStatus(false);
            } else {
                inlineStatus($button, 'error', (res.data && res.data.message) || 'Could not save settings.');
            }
        }).fail(function (xhr) {
            inlineStatus($button, 'error', requestErrorMessage(xhr, 'Could not save settings.'));
        }).always(function () {
            setBusy($button, false);
        });
    });

    $(document).on('change', '.gs-logging-toggle', function () {
        const $toggle = $(this);
        const enabled = $toggle.is(':checked');
        $toggle.prop('disabled', true);

        ajax('guru_support_log_settings', {enabled: enabled ? 1 : 0}).done(function (res) {
            notice((res.data && res.data.message) || 'Could not update logging.', !!res.success);
            if (!res.success) {
                $toggle.prop('checked', !enabled);
            }
        }).fail(function () {
            $toggle.prop('checked', !enabled);
        }).always(function () {
            $toggle.prop('disabled', false);
        });
    });

    $(document).on('click', '.gs-check-mail', function () {
        const $button = $(this);
        setBusy($button, true);
        inlineStatus($button, 'busy');
        ajax('guru_support_check_mail', {}).done(function (res) {
            inlineStatus($button, res.success ? 'success' : 'error', (res.data && res.data.message) || (res.success ? 'Mail check complete.' : 'Mail check failed.'));
            if (res.success) {
                updateMenuBadge(res.data.newCount);
                if (ticketListCanRefresh()) {
                    loadTab('tickets', renderedQueueArgs() || {}, false);
                }
                refreshMailStatus(false);
            }
        }).fail(function (xhr) {
            inlineStatus($button, 'error', requestErrorMessage(xhr, 'Mail check failed.'));
        }).always(function () {
            setBusy($button, false);
        });
    });

    $(document).on('click', '.gs-test-imap', function () {
        const $button = $(this);
        setBusy($button, true);
        inlineStatus($button, 'busy');
        ajax('guru_support_test_imap', {}).done(function (res) {
            inlineStatus($button, res.success ? 'success' : 'error', (res.data && res.data.message) || (res.success ? 'IMAP connection successful.' : 'IMAP test failed.'));
        }).fail(function (xhr) {
            inlineStatus($button, 'error', requestErrorMessage(xhr, 'IMAP test failed.'));
        }).always(function () {
            setBusy($button, false);
        });
    });

    $(document).on('click', '.gs-test-smtp', function () {
        const $button = $(this);
        setBusy($button, true);
        inlineStatus($button, 'busy');
        ajax('guru_support_test_smtp', {}).done(function (res) {
            inlineStatus($button, res.success ? 'success' : 'error', (res.data && res.data.message) || (res.success ? 'SMTP connection successful.' : 'SMTP test failed.'));
        }).fail(function (xhr) {
            inlineStatus($button, 'error', requestErrorMessage(xhr, 'SMTP test failed.'));
        }).always(function () {
            setBusy($button, false);
        });
    });

    $(document).on('click', '.gs-send-test', function () {
        const $button = $(this);
        setBusy($button, true);
        inlineStatus($button, 'busy');
        ajax('guru_support_send_test', {email: $('#gs-test-email').val()}).done(function (res) {
            inlineStatus($button, res.success ? 'success' : 'error', (res.data && res.data.message) || (res.success ? 'Test email sent.' : 'Test email failed.'));
        }).fail(function (xhr) {
            inlineStatus($button, 'error', requestErrorMessage(xhr, 'Test email failed.'));
        }).always(function () {
            setBusy($button, false);
        });
    });

    function normalizeHex(value) {
        value = String(value || '').trim();
        if (/^#[0-9a-f]{3}$/i.test(value)) {
            value = '#' + value[1] + value[1] + value[2] + value[2] + value[3] + value[3];
        }
        return /^#[0-9a-f]{6}$/i.test(value) ? value.toUpperCase() : '';
    }

    function updateAlertPreview() {
        const $form = $('#gs-settings-form');
        if (!$form.length) {
            return;
        }

        $('.gs-preview-attention').css({
            backgroundColor: $form.find('[name="attention_bg"]').val(),
            color: $form.find('[name="attention_text"]').val()
        });
        $('.gs-preview-urgent').css({
            backgroundColor: $form.find('[name="urgent_bg"]').val(),
            color: $form.find('[name="urgent_text"]').val()
        });
    }

    function initColorPickers() {
        $content.find('.gs-hex-color').each(function () {
            const input = this;
            const $input = $(input);

            if ($input.data('gsColorReady')) {
                return;
            }

            ['mousedown', 'click', 'focus'].forEach(function (eventName) {
                input.addEventListener(eventName, function (event) {
                    event.stopImmediatePropagation();
                }, true);
            });

            $input.wpColorPicker({
                change: function (event, ui) {
                    $input.val(ui.color.toString()).trigger('input').trigger('change');
                },
                clear: function () {
                    $input.val('').trigger('input').trigger('change');
                },
                open: function () {
                    $content.find('.gs-hex-color').not($input).each(function () {
                        const $other = $(this);
                        if ($other.data('gsColorReady')) {
                            $other.wpColorPicker('close');
                        }
                    });
                }
            });

            $input.data('gsColorReady', true);
        });
    }

    function updateButtonPreview() {
        const $form = $('#gs-settings-form');
        if (!$form.length) {
            return;
        }
        const $button = $('.gs-preview-button');
        const $fontSelect = $form.find('[name="button_font"]');
        const fontMode = $fontSelect.val() || 'inherit';
        const fontFamily = fontMode === 'custom'
            ? ($form.find('[name="button_font_custom"]').val() || 'inherit')
            : ($fontSelect.find('option:selected').data('family') || 'inherit');
        $form.find('.gs-custom-font-field').toggleClass('is-hidden', fontMode !== 'custom');
        $button.css({
            backgroundColor: $form.find('[name="button_bg"]').val(),
            color: $form.find('[name="button_color"]').val(),
            fontFamily: fontFamily,
            fontWeight: $form.find('[name="button_weight"]').val(),
            fontSize: ($form.find('[name="button_size"]').val() || 14) + 'px',
            paddingTop: ($form.find('[name="button_pad_y"]').val() || 0) + 'px',
            paddingBottom: ($form.find('[name="button_pad_y"]').val() || 0) + 'px',
            paddingLeft: ($form.find('[name="button_pad_x"]').val() || 0) + 'px',
            paddingRight: ($form.find('[name="button_pad_x"]').val() || 0) + 'px',
            borderRadius: ($form.find('[name="button_radius"]').val() || 0) + 'px',
            borderWidth: ($form.find('[name="button_border_width"]').val() || 0) + 'px',
            borderStyle: 'solid',
            borderColor: $form.find('[name="button_border_color"]').val()
        });
        $button.data('hoverBg', $form.find('[name="button_hover_bg"]').val());
        $button.data('hoverColor', $form.find('[name="button_hover_color"]').val());
        $button.data('normalBg', $form.find('[name="button_bg"]').val());
        $button.data('normalColor', $form.find('[name="button_color"]').val());
        updateAlertPreview();
    }

    $(document).on('input change', '#gs-settings-form input, #gs-settings-form select', updateButtonPreview);

    $(document).on('blur', '.gs-hex-color', function () {
        const $input = $(this);
        const hex = normalizeHex($input.val());
        if (hex) {
            $input.val(hex);
            if ($input.wpColorPicker) {
                $input.wpColorPicker('color', hex);
            }
        }
    });
    $(document).on('mouseenter', '.gs-preview-button', function () {
        $(this).css({backgroundColor: $(this).data('hoverBg'), color: $(this).data('hoverColor')});
    });
    $(document).on('mouseleave', '.gs-preview-button', function () {
        $(this).css({backgroundColor: $(this).data('normalBg'), color: $(this).data('normalColor')});
    });


    window.addEventListener('beforeunload', function (e) {
        if (!composerHasUnsavedChanges()) {
            return;
        }
        e.preventDefault();
        e.returnValue = '';
    });

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden && mailPolling && mailStatusDue && Date.now() >= mailStatusDue) {
            refreshMailStatus(true);
        }
    });

    window.addEventListener('popstate', function () {
        const targetUrl = window.location.href;
        const params = new URLSearchParams(window.location.search);
        const loadTarget = function () {
            loadTab(params.get('tab') || 'tickets', {
            ticket: params.get('ticket') || 0,
            filter: params.get('filter') || 'working',
            search: params.get('search') || '',
            paged: params.get('paged') || 1,
            queue_status: params.get('queue_status') || '',
            priority: params.get('priority') || '',
            date_from: params.get('date_from') || '',
            date_to: params.get('date_to') || '',
                customer_user: params.get('customer_user') || 0,
                customer_email: params.get('customer_email') || '',
                activity_agent: params.get('activity_agent') || 0,
                activity_event: params.get('activity_event') || '',
                activity_search: params.get('activity_search') || '',
                activity_from: params.get('activity_from') || '',
                activity_to: params.get('activity_to') || '',
                activity_page: params.get('activity_page') || 1
            }, false, false, false, true);
        };

        if (composerHasUnsavedChanges()) {
            history.pushState(currentDeskState, '', currentDeskUrl);
            confirmUnsavedChanges(function () {
                clearEditor('gs-agent-reply');
                const input = document.getElementById('gs-agent-attachments');
                if (input) {
                    input.value = '';
                }
                window.location.href = targetUrl;
            });
            return;
        }

        currentDeskUrl = targetUrl;
        currentDeskState = history.state;
        loadTarget();
    });

    $(function () {
        elevateFrontendModals();
        initEditors();
        initColorPickers();
        refreshComposer();
        updateButtonPreview();
        updateBulkSelection();
        updateCurrentTime();
        window.setInterval(updateCurrentTime, 1000);
        scheduleMailStatus(nextMailCheck, mailPolling, false);
    });

    $(window).on('load', initEditors);

    const initialThread = $content.find('.gs-thread')[0];
    if (initialThread) {
        const scrollInitialTicket = function () {
            if (initialThread.isConnected) {
                scrollToLatestReply();
            }
        };
        if (document.readyState === 'complete') {
            scrollInitialTicket();
        } else {
            $(window).one('load', scrollInitialTicket);
        }
    }
})(jQuery);
