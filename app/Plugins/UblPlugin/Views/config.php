<?php

/**
 * @var array $settings
 * @var array $invoiceFormats
 */
?>

<?= form_open(site_url('plugins/saveConfig/ubl'), ['id' => 'config_form', 'class' => 'form-horizontal']) ?>
<div id="config_wrapper">
    <fieldset id="config_info">
        <div id="plugins_header"><?= lang('UblPlugin.configuration') ?></div>
        <ul id="error_message_box" class="error_message_box"></ul>

        <div class="form-group form-group-sm">
            <?= form_label(lang('UblPlugin.invoice_format'), 'invoice_format', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <?= form_dropdown(
                    'invoice_format',
                    esc($invoiceFormats),
                    esc($settings['invoice_format'] ?? 'both'),
                    'id="invoice_format" class="form-control input-sm"'
                ) ?>
                <span class="help-block"><?= lang('UblPlugin.invoice_format_help') ?></span>
            </div>
        </div>

        <?= form_submit([
            'name'  => 'submit_ubl',
            'id'    => 'submit_ubl',
            'value' => lang('Common.submit'),
            'class' => 'btn btn-primary btn-sm pull-right'
        ]) ?>
    </fieldset>
</div>
<?= form_close() ?>

<script type="text/javascript">
    $(document).ready(function() {
        $('#config_form').validate($.extend(form_support.handler, {
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    success: function(response) {
                        $.notify({ message: response.message }, { type: response.success ? 'success' : 'danger' });
                        if (response.success) {
                            $('#plugin-config-modal').modal('hide');
                        }
                    },
                    dataType: 'json'
                });
            },
            errorLabelContainer: '#error_message_box'
        }));
    });
</script>