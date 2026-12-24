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

        <div class="form-group form-group-sm">
            <?= form_label('API Key', 'api_key', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <?= form_password(['name' => 'api_key', 'id' => 'api_key', 'class' => 'form-control input-sm', 'value' => '', 'placeholder' => ($settings['api_key_set'] ?? false) ? 'Leave blank to keep the stored key' : '', 'autocomplete' => 'new-password']) ?>
                <?= form_hidden('api_key_changed', '0') ?>
            </div>
        </div>

        <?= form_submit(['name' => 'submit_sumup', 'id' => 'submit_sumup', 'value' => lang('Common.submit') ?? 'Submit', 'class' => 'btn btn-primary btn-sm pull-right']) ?>
    </fieldset>
</div>
<?= form_close() ?>

<script type="text/javascript">
    $(document).ready(function() {
        $('#api_key').on('input', function() {
            $('input[name="api_key_changed"]').val('1');
        });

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
