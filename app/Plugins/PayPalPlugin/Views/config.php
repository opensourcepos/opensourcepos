<?php
/**
 * @var array $settings
 */
?>

<?= form_open(site_url('plugins/saveConfig/paypal'), ['id' => 'config_form', 'class' => 'form-horizontal']) ?>
<div id="config_wrapper">
    <fieldset id="config_info">
        <div id="plugins_header"><?= lang('Common.configuration') ?? 'Configuration' ?></div>
        <ul id="error_message_box" class="error_message_box"></ul>

        <div class="form-group form-group-sm">
            <?= form_label('Client ID', 'client_id', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <?= form_input(['name' => 'client_id', 'id' => 'client_id', 'class' => 'form-control input-sm', 'value' => $settings['client_id'] ?? '']) ?>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label('Client Secret', 'client_secret', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-8">
                <?= form_password(['name' => 'client_secret', 'id' => 'client_secret', 'class' => 'form-control input-sm', 'value' => '', 'placeholder' => ($settings['client_secret_set'] ?? false) ? 'Leave blank to keep the stored secret' : '', 'autocomplete' => 'new-password']) ?>
                <?= form_hidden('client_secret_changed', '0') ?>
            </div>
        </div>

        <div class="form-group form-group-sm">
            <?= form_label('Mode', 'mode', ['class' => 'control-label col-xs-3']) ?>
            <div class="col-xs-4">
                <?= form_dropdown('mode', ['sandbox' => 'Sandbox', 'live' => 'Live'], $settings['mode'] ?? 'sandbox', ['id' => 'mode', 'class' => 'form-control input-sm']) ?>
            </div>
        </div>

        <?= form_submit(['name' => 'submit_paypal', 'id' => 'submit_paypal', 'value' => lang('Common.submit') ?? 'Submit', 'class' => 'btn btn-primary btn-sm pull-right']) ?>
    </fieldset>
</div>
<?= form_close() ?>

<script type="text/javascript">
    $(document).ready(function() {
        $('#client_secret').on('input', function() {
            $('input[name="client_secret_changed"]').val('1');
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
