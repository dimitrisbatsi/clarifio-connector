/* Συγχρονισμός προϊόντων και ιστορικού παραγγελιών από τη σελίδα του plugin. */
(function ($) {
    'use strict';

    var config = window.clarifioAdmin;
    var i18n = config.i18n;
    var CHUNK_SIZE = 50;

    // Αντικαθιστά %1$s, %2$s... με τα ορίσματα (όπως το sprintf της PHP)
    function format(text) {
        var values = arguments;
        return text.replace(/%(\d+)\$s/g, function (match, i) { return values[i]; });
    }

    // Αναγνώσιμο κείμενο από οποιοδήποτε σφάλμα (string, Error, jqXHR, απάντηση του API)
    function errorText(e) {
        if (!e) return i18n.unknownError;
        if (typeof e === 'string') return e;
        if (e instanceof Error) return e.message;
        if (e.responseJSON && e.responseJSON.data) return errorText(e.responseJSON.data);
        if (e.status !== undefined && e.statusText !== undefined) return 'HTTP ' + e.status + ' ' + e.statusText;
        if (e.message || e.Message) return String(e.message || e.Message);
        try { return JSON.stringify(e); } catch (x) { return String(e); }
    }

    function show($target, type, label, message) {
        $target.empty().append($('<div>').addClass('clarifio-callout is-' + type)
            .append($('<p>').append($('<strong>').text(label), ' ', document.createTextNode(message))));
    }

    function post(action, data) {
        return $.post(config.ajaxUrl, $.extend({ action: action, security: config.nonce }, data));
    }

    $('#clarifio-sync-btn').on('click', function () {
        var $button = $(this), $result = $('#clarifio-sync-result').empty(), label = $button.text();
        $button.prop('disabled', true).text(i18n.syncInProgress);
        post('clarifio_sync_products').done(function (response) {
            if (response.success) show($result, 'success', i18n.success, errorText(response.data));
            else show($result, 'error', i18n.error, errorText(response.data));
        }).fail(function (xhr) {
            show($result, 'error', i18n.requestFailed, errorText(xhr));
        }).always(function () {
            $button.prop('disabled', false).text(label);
        });
    });

    $('#clarifio-sync-orders-btn').on('click', async function () {
        var $button = $(this).prop('disabled', true);
        var $progress = $('#clarifio-progress').prop('hidden', false);
        var $result = $('#clarifio-sync-orders-result').empty();
        var done = 0, total = 0;

        function progress(text) {
            var percent = total ? Math.round(done / total * 100) : 0;
            $('#clarifio-progress-text').text(text);
            $('#clarifio-progress-percent').text(percent + '%');
            $('#clarifio-progress-bar').val(percent);
        }

        progress(i18n.preparing);
        try {
            var response = await post('clarifio_get_orders_for_sync');
            if (!response.success) throw response.data;
            var ids = response.data.order_ids || [];
            total = ids.length;
            if (!total) {
                $progress.prop('hidden', true);
                show($result, 'warning', i18n.noOrdersTitle, i18n.noOrdersMsg);
                return;
            }

            for (var i = 0; i < total; i += CHUNK_SIZE) {
                var chunk = ids.slice(i, i + CHUNK_SIZE);
                progress(format(i18n.sendingOrders, i + 1, i + chunk.length, total));
                var sent = await post('clarifio_process_order_chunk', { order_ids: chunk });
                if (!sent.success) throw sent.data;
                done += chunk.length;
            }
            progress(i18n.completed);
            show($result, 'success', i18n.success, format(i18n.ordersSynced, done));
        } catch (error) {
            // Σταματάμε στο πρώτο σφάλμα (π.χ. 402 παύση ή λήξη συνδρομής), ώστε να μη στέλνουμε άσκοπα τα υπόλοιπα τμήματα
            show($result, 'error', format(i18n.stoppedAfter, done, total), errorText(error));
        } finally {
            $button.prop('disabled', false);
        }
    });
})(jQuery);
