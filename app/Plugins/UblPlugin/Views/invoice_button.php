<?php

/**
 * "Download UBL" and "Email UBL" buttons injected into the sale invoice view.
 *
 * @var int $saleId
 */
?>
<a href="<?= site_url('ubl/download/' . $saleId) ?>" class="btn btn-default btn-sm" id="download_ubl_button">
    <?= '<span class="glyphicon glyphicon-download-alt">&nbsp;</span>' . lang('UblPlugin.download_ubl') ?>
</a>
<button type="button" class="btn btn-default btn-sm" id="email_ubl_button">
    <?= '<span class="glyphicon glyphicon-envelope">&nbsp;</span>' . lang('UblPlugin.email_ubl') ?>
</button>

<script type="text/javascript">
    $(document).ready(function() {
        $("#email_ubl_button").click(function() {
            var $btn = $(this);

            if ($btn.hasClass('disabled')) {
                return;
            }

            $btn.addClass('disabled');

            // The CSRF token is appended by the $.ajax wrapper in partial/header_js.
            $.post('<?= site_url('ubl/email/' . $saleId) ?>', {}, function(response) {
                $.notify({
                    message: response.message
                }, {
                    type: response.success ? 'success' : 'danger'
                });
            }, 'json').always(function() {
                $btn.removeClass('disabled');
            });
        });
    });
</script>