(function ($) {
    'use strict';

    const cfg = window.GuruSupportFront || {};
    const $notice = $('#gs-front-notice');

    function notice(message, ok) {
        $notice.removeClass('is-error is-success')
            .addClass(ok ? 'is-success' : 'is-error')
            .text(message)
            .prop('hidden', false);
        window.setTimeout(function () {
            $notice.prop('hidden', true);
        }, 5000);
    }

    let editorInitAttempts = 0;
    let editorInitTimer = null;
    const inlineUploadCounts = {};

    function editorApiReady() {
        return !!(window.wp && wp.editor && wp.editor.initialize);
    }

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

        const fd = new FormData();
        let uploadError = '';

        fd.append('action', 'guru_support_inline_upload');
        fd.append('nonce', cfg.inlineNonce);
        fd.append('inline_token', cfg.inlineToken);
        fd.append('ticket', parseInt($('#' + editorId).attr('data-ticket') || 0, 10));
        const blob = blobInfo.blob();
        fd.append('image', blob, inlineImageFilename((blobInfo.filename ? blobInfo.filename() : '') || 'pasted-image.png', blob));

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

        $('.gs-front-editor').each(function () {
            if ($(this).closest('.gs-front-modal[hidden]').length) {
                return;
            }
            if (!this.id || (window.tinymce && tinymce.get(this.id)) || $('#wp-' + this.id + '-wrap').length) {
                return;
            }

            const editorId = this.id;
            wp.editor.initialize(editorId, {
                tinymce: {
                    wpautop: true,
                    plugins: 'charmap image lists paste tabfocus wordpress wpautoresize wpeditimage wplink wptextpattern',
                    toolbar1: 'bold italic bullist numlist blockquote link unlink undo redo',
                    paste_data_images: true,
                    automatic_uploads: true,
                    content_style: 'img{max-width:100%;height:auto;}',
                    images_upload_handler: function (blobInfo, success, failure) {
                        uploadInlineImage(editorId, blobInfo, success, failure);
                    },
                    setup: function (editor) {
                        if (editorId === 'gs-front-reply-body') {
                            editor.on('init input change keyup SetContent Undo Redo', updateCloseTicketState);
                        }
                    }
                },
                quicktags: true,
                mediaButtons: false
            });
        });
    }

    function editorValue(id) {
        if (window.tinymce && tinymce.get(id)) {
            return tinymce.get(id).getContent();
        }
        return $('#' + id).val() || '';
    }

    function replyHasContent() {
        const html = editorValue('gs-front-reply-body');
        if (!html) {
            return false;
        }

        const $test = $('<div>').html(html);
        const text = ($test.text() || '').replace(/\u00a0/g, ' ').trim();
        return !!text || $test.find('img, video, audio, iframe, object, embed').length > 0;
    }

    function updateCloseTicketState() {
        const $button = $('.gs-front-close-ticket');
        if (!$button.length || $button.prop('hidden')) {
            return;
        }

        const disabled = replyHasContent();
        $button
            .prop('disabled', disabled)
            .attr('aria-disabled', disabled ? 'true' : 'false')
            .attr('title', disabled ? (cfg.closeTicketDisabled || 'Send or clear your reply before closing the ticket.') : '');
    }

    function clearEditor(id) {
        if (window.tinymce && tinymce.get(id)) {
            tinymce.get(id).setContent('');
        }
        $('#' + id).val('');
        if (id === 'gs-front-reply-body') {
            updateCloseTicketState();
        }
    }

    function send(action, fd) {
        fd.append('action', action);
        fd.append('nonce', cfg.nonce);
        return $.ajax({
            url: cfg.ajaxUrl,
            method: 'POST',
            data: fd,
            processData: false,
            contentType: false
        });
    }

    function loadTicketPage(page) {
        const $results = $('#gs-front-ticket-results');
        if (!$results.length) {
            return;
        }

        page = Math.max(1, parseInt(page || 1, 10));
        $results.addClass('is-loading').attr('aria-busy', 'true');

        $.ajax({
            url: cfg.ajaxUrl,
            method: 'POST',
            data: {
                action: 'guru_support_front_tickets',
                nonce: cfg.nonce,
                page: page
            }
        }).done(function (res) {
            if (!res || !res.success) {
                notice((res && res.data && res.data.message) || 'Support tickets could not be loaded.', false);
                return;
            }

            $results.html(res.data.html);

            const url = new URL(window.location.href);
            if (parseInt(res.data.page || 1, 10) > 1) {
                url.searchParams.set('gs_page', res.data.page);
            } else {
                url.searchParams.delete('gs_page');
            }
            window.history.replaceState({}, '', url.toString());
        }).fail(function () {
            notice('Support tickets could not be loaded.', false);
        }).always(function () {
            $results.removeClass('is-loading').removeAttr('aria-busy');
        });
    }

    let newTicketOpener = null;

    function openNewTicketModal(opener) {
        const $modal = $('#gs-new-ticket-modal');
        if (!$modal.length) {
            return;
        }

        if ($modal.parent().get(0) !== document.body) {
            $modal.appendTo(document.body);
        }

        newTicketOpener = opener || document.activeElement;
        $modal.prop('hidden', false).attr('aria-hidden', 'false');
        $('body').addClass('gs-support-modal-open');

        initEditors();

        window.setTimeout(function () {
            const subject = $modal.find('input[name="subject"]').get(0);
            if (subject) {
                subject.focus();
            }
        }, 50);
    }

    function closeNewTicketModal() {
        const $modal = $('#gs-new-ticket-modal');
        if (!$modal.length || $modal.prop('hidden')) {
            return;
        }

        $modal.prop('hidden', true).attr('aria-hidden', 'true');
        $('body').removeClass('gs-support-modal-open');

        if (newTicketOpener && document.contains(newTicketOpener)) {
            newTicketOpener.focus();
        }
    }

    let closeTicketOpener = null;

    function openCloseTicketModal(opener) {
        if (replyHasContent()) {
            updateCloseTicketState();
            notice(cfg.closeTicketDisabled || 'Send or clear your reply before closing the ticket.', false);
            return;
        }

        const $modal = $('#gs-front-close-modal');
        if (!$modal.length) {
            return;
        }

        if ($modal.parent().get(0) !== document.body) {
            $modal.appendTo(document.body);
        }

        closeTicketOpener = opener || document.activeElement;
        $modal.find('#gs-front-close-title').text(cfg.closeTicketTitle || 'Close Ticket');
        $modal.find('#gs-front-close-message').text(cfg.closeTicketMessage || 'Close this ticket? You can reopen it later by replying from the Support page or by email.');
        $modal.find('.gs-front-close-confirm').text(cfg.closeTicketButton || 'Close Ticket');
        $modal.prop('hidden', false).attr('aria-hidden', 'false');
        $('body').addClass('gs-support-modal-open');

        window.setTimeout(function () {
            $modal.find('.gs-front-close-confirm').trigger('focus');
        }, 0);
    }

    function closeCloseTicketModal() {
        const $modal = $('#gs-front-close-modal');
        if (!$modal.length || $modal.prop('hidden')) {
            return;
        }

        $modal.prop('hidden', true).attr('aria-hidden', 'true');
        $('body').removeClass('gs-support-modal-open');

        if (closeTicketOpener && document.contains(closeTicketOpener)) {
            closeTicketOpener.focus();
        }
        closeTicketOpener = null;
    }

    $(document).on('click', '.gs-front-page', function () {
        loadTicketPage($(this).data('page'));
    });

    $(document).on('click', '.gs-open-new-ticket', function () {
        openNewTicketModal(this);
    });

    $(document).on('click', '.gs-close-new-ticket', function () {
        closeNewTicketModal();
    });

    $(document).on('mousedown', '#gs-new-ticket-modal', function (e) {
        if (e.target === this) {
            closeNewTicketModal();
        }
    });

    $(document).on('keydown', function (e) {
        const $modal = $('#gs-new-ticket-modal');
        if (!$modal.length || $modal.prop('hidden')) {
            return;
        }

        if (e.key === 'Escape') {
            e.preventDefault();
            closeNewTicketModal();
            return;
        }

        if (e.key !== 'Tab') {
            return;
        }

        const $focusable = $modal.find('button:not(:disabled), input:not(:disabled), textarea:not(:disabled), select:not(:disabled), a[href], [tabindex]:not([tabindex="-1"])').filter(':visible');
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
    });

    $(document).on('input change keyup', '#gs-front-reply-body', updateCloseTicketState);

    $(document).on('click', '#wp-gs-front-reply-body-wrap .wp-switch-editor', function () {
        window.setTimeout(updateCloseTicketState, 0);
    });

    $(document).on('click', '.gs-front-close-ticket', function () {
        openCloseTicketModal(this);
    });

    $(document).on('click', '.gs-front-close-cancel', function () {
        closeCloseTicketModal();
    });

    $(document).on('mousedown', '#gs-front-close-modal', function (e) {
        if (e.target === this) {
            closeCloseTicketModal();
        }
    });

    $(document).on('keydown', function (e) {
        const $modal = $('#gs-front-close-modal');
        if (!$modal.length || $modal.prop('hidden')) {
            return;
        }

        if (e.key === 'Escape') {
            e.preventDefault();
            closeCloseTicketModal();
            return;
        }

        if (e.key !== 'Tab') {
            return;
        }

        const $focusable = $modal.find('button:not(:disabled), a[href], [tabindex]:not([tabindex="-1"])').filter(':visible');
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
    });

    $(document).on('click', '.gs-front-close-confirm', function () {
        const $button = $(this);
        const fd = new FormData();

        if (replyHasContent()) {
            closeCloseTicketModal();
            updateCloseTicketState();
            notice(cfg.closeTicketDisabled || 'Send or clear your reply before closing the ticket.', false);
            return;
        }

        fd.append('ticket', $button.data('ticket'));
        $button.prop('disabled', true);

        send('guru_support_front_close', fd).done(function (res) {
            if (!res.success) {
                notice((res.data && res.data.message) || 'Ticket could not be closed.', false);
                return;
            }

            closeCloseTicketModal();
            window.location.href = cfg.supportUrl || window.location.pathname;
        }).fail(function () {
            notice('Ticket could not be closed.', false);
        }).always(function () {
            $button.prop('disabled', false);
        });
    });

    $(document).on('submit', '#gs-front-new-form', function (e) {
        e.preventDefault();
        if ((inlineUploadCounts['gs-front-new-body'] || 0) > 0) {
            notice(cfg.waitForImages || 'Wait for pasted images to finish uploading before sending.', false);
            return;
        }
        const form = this;
        const fd = new FormData(form);
        fd.set('body', editorValue('gs-front-new-body'));
        fd.set('inline_token', cfg.inlineToken || '');
        const $button = $(form).find('button[type="submit"]');
        $button.prop('disabled', true);

        send('guru_support_front_new', fd).done(function (res) {
            if (!res.success) {
                notice((res.data && res.data.message) || 'Ticket could not be created.', false);
                return;
            }
            notice(res.data.message, true);
            window.location.href = res.data.url;
        }).fail(function () {
            notice('Ticket could not be created.', false);
        }).always(function () {
            $button.prop('disabled', false);
        });
    });

    $(document).on('submit', '#gs-front-reply-form', function (e) {
        e.preventDefault();
        if ((inlineUploadCounts['gs-front-reply-body'] || 0) > 0) {
            notice(cfg.waitForImages || 'Wait for pasted images to finish uploading before sending.', false);
            return;
        }
        const form = this;
        const fd = new FormData(form);
        fd.append('ticket', $(form).data('ticket'));
        fd.set('body', editorValue('gs-front-reply-body'));
        fd.set('inline_token', cfg.inlineToken || '');
        const $button = $(form).find('button[type="submit"]');
        $button.prop('disabled', true);

        send('guru_support_front_reply', fd).done(function (res) {
            if (!res.success) {
                notice((res.data && res.data.message) || 'Reply could not be added.', false);
                return;
            }
            $('#gs-front-thread').append(res.data.html);
            clearEditor('gs-front-reply-body');
            $(form).find('input[type="file"]').val('');
            $('.gs-front-head .gs-front-status')
                .attr('class', 'gs-front-status gs-front-status-' + res.data.statusKey)
                .text(res.data.status);

            if (res.data.statusKey !== 'closed') {
                const $replyCard = $(form).closest('.gs-front-reply-card');
                $replyCard.find('.gs-front-reply-title').text(res.data.replyTitle || 'Reply');
                $replyCard.find('.gs-front-reopen-note').remove();
                $button.text(res.data.replyButton || 'Submit Reply');
                $('.gs-front-close-ticket').prop('hidden', false);
                updateCloseTicketState();
            }

            notice(res.data.message, true);
        }).fail(function () {
            notice('Reply could not be added.', false);
        }).always(function () {
            $button.prop('disabled', false);
        });
    });

    initEditors();
    updateCloseTicketState();

    const latestReply = $('#gs-front-thread').children('.gs-front-message-agent, .gs-front-message-customer').last()[0];
    if (latestReply) {
        const scrollInitialTicket = function () {
            window.requestAnimationFrame(function () {
                const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                latestReply.scrollIntoView({block: 'start', behavior: reducedMotion ? 'instant' : 'smooth'});
            });
        };
        if (document.readyState === 'complete') {
            scrollInitialTicket();
        } else {
            $(window).one('load', scrollInitialTicket);
        }
    }
})(jQuery);
