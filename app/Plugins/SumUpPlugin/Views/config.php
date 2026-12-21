<?php
/**
 * @var array $settings
 */
?>

<?= form_open(site_url('plugins/saveConfig/sumup'), ['id' => 'config_form', 'class' => 'form-horizontal']) ?>
<div id="config_wrapper">
    <fieldset id="config_info">
        <div id="plugins_header"><?= lang('Common.configuration') ?? 'Configuration' ?></div>
        <ul id="error_message_box" class="error_message_box"></ul>

        <div class="form-group form-group-sm">
            <?= form_label('Merchant Code', 'merchant_code', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <?= form_input(['name' => 'merchant_code', 'id' => 'merchant_code', 'class' => 'form-control input-sm', 'value' => $settings['merchant_code'] ?? '']) ?>
            </div>
        </div>

        <?= form_submit(['name' => 'submit_sumup', 'id' => 'submit_sumup', 'value' => lang('Common.submit') ?? 'Submit', 'class' => 'btn btn-primary btn-sm pull-right']) ?>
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
