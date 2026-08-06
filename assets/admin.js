/* QS Connector — admin.js (ES5, jQuery) */
jQuery(function ($) {
    'use strict';

    var ajax  = QSConnector.ajax_url;
    var nonce = QSConnector.nonce;

    function notice(msg, type) {
        var $n = $('#qs-notice');
        if (!$n.length) return;
        type = type || 'success';
        $n.removeClass('notice-success notice-error notice-warning notice-info')
          .addClass('notice-' + type)
          .find('p').text(msg);
        $n.show();
        if (type === 'success') {
            setTimeout(function () { $n.fadeOut(); }, 5000);
        }
    }

    function busy($btn, text) {
        $btn.prop('disabled', true).data('orig', $btn.text()).text(text || '…');
    }

    function done($btn) {
        $btn.prop('disabled', false).text($btn.data('orig') || $btn.text());
    }

    // Refresh from Drive
    $(document).on('click', '#qs-refresh-sheets', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var $btn = $(this);
        busy($btn, 'Fetching…');
        $.post(ajax, { action: 'qs_connector_refresh_sheets', nonce: nonce }, function (res) {
            done($btn);
            if (res.success) {
                notice(res.data.message, 'success');
                setTimeout(function () { location.reload(); }, 1500);
            } else {
                notice('Error: ' + res.data, 'error');
            }
        }).fail(function () { done($btn); notice('Request failed.', 'error'); });
    });
});
