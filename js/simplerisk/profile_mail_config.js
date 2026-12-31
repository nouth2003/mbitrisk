/**
 * Profile page — Mail Configuration (SMTP) panel.
 */
(function ($) {
    'use strict';

    if (!$) {
        return;
    }

    function toggleTransport() {
        var transport = $('#profile-mail-transport').val();
        var showSmtp = transport === 'smtp';
        $('.profile-mail-smtp').toggle(showSmtp);
        if (!showSmtp) {
            $('.profile-mail-smtpauth').hide();
        } else {
            toggleSmtpAuth();
        }
    }

    function toggleSmtpAuth() {
        var transport = $('#profile-mail-transport').val();
        var auth = $('#profile-mail-smtpauth').is(':checked');
        $('.profile-mail-smtpauth').toggle(transport === 'smtp' && auth);
    }

    function showInlineMessage(type, text) {
        var $box = $('#profile-mail-inline-message');
        if (!$box.length) {
            if (typeof showAlertFromMessage === 'function') {
                showAlertFromMessage(text);
            } else {
                window.alert(text);
            }
            return;
        }
        $box.removeClass('d-none alert-success alert-danger alert-warning')
            .addClass(type === 'success' ? 'alert-success' : 'alert-danger')
            .text(text)
            .removeClass('d-none');
    }

    function bindTestButton() {
        $('#profile-mail-test-btn').on('click', function () {
            var $btn = $(this).prop('disabled', true);
            var label = $btn.text();
            $btn.text('Sending…');
            $.ajax({
                url: 'test_mail.php',
                type: 'POST',
                dataType: 'json',
                timeout: 45000
            }).done(function (res) {
                showInlineMessage(res && res.success ? 'success' : 'error', (res && res.message) ? res.message : 'Request failed');
            }).fail(function (xhr) {
                var msg = 'Test email request failed';
                try {
                    var body = xhr.responseJSON || JSON.parse(xhr.responseText);
                    if (body && body.message) {
                        msg = body.message;
                    }
                } catch (ignore) {}
                showInlineMessage('error', msg);
            }).always(function () {
                $btn.prop('disabled', false).text(label);
            });
        });
    }

    $(function () {
        if (!$('#profile-mail-config-form').length) {
            return;
        }
        $('#profile-mail-transport').on('change', toggleTransport);
        $('#profile-mail-smtpauth').on('change', toggleSmtpAuth);
        toggleTransport();
        bindTestButton();
    });
}(window.jQuery));
