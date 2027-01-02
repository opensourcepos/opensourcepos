<?php
/**
 * @var array $config
 * @var bool $smtp_pass_set
 */
?>

<?= form_open('config/saveEmail/', ['id' => 'email_config_form', 'enctype' => 'multipart/form-data', 'class' => 'form-horizontal']) ?>
    <div id="config_wrapper">
        <fieldset id="config_info">

            <div id="required_fields_message"><?= lang('Common.fields_required_message') ?></div>
            <ul id="email_error_message_box" class="error_message_box"></ul>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.email_protocol'), 'protocol', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-sm-4 col-md-3 col-lg-2">
                    <?= form_dropdown(
                        'protocol',
                        [
                            'mail'     => 'Mail',
                            'sendmail' => 'Sendmail',
                            'smtp'     => 'SMTP'
                        ],
                        $config['protocol'],
                        'class="form-control input-sm" id="protocol"'
                    ) ?>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.email_mailpath'), 'mailpath', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-sm-6 col-md-5 col-lg-4">
                    <?= form_input([
                        'name'  => 'mailpath',
                        'id'    => 'mailpath',
                        'class' => 'form-control input-sm',
                        'value' => $config['mailpath']
                    ]) ?>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.email_smtp_host'), 'smtp_host', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-sm-6 col-md-5 col-lg-4">
                    <?= form_input([
                        'name'  => 'smtp_host',
                        'id'    => 'smtp_host',
                        'class' => 'form-control input-sm',
                        'value' => $config['smtp_host']
                    ]) ?>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.email_smtp_port'), 'smtp_port', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-sm-4 col-md-3 col-lg-2">
                    <?= form_input([
                        'type'  => 'number',
                        'name'  => 'smtp_port',
                        'id'    => 'smtp_port',
                        'class' => 'form-control input-sm',
                        'value' => $config['smtp_port']
                    ]) ?>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.email_smtp_crypto'), 'smtp_crypto', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-sm-4 col-md-3 col-lg-2">
                    <?= form_dropdown(
                        'smtp_crypto',
                        [
                            'none' => 'None',
                            'tls'  => 'TLS (STARTTLS)',
                            'ssl'  => 'SSL / implicit TLS',
                            'auto' => 'Auto (Port-based)'
                        ],
                        !empty($config['smtp_crypto']) ? $config['smtp_crypto'] : 'none',
                        'class="form-control input-sm" id="smtp_crypto"'
                    ) ?>
                    <div id="unencrypted_warning" class="alert alert-warning" style="display: none; margin-top: 10px; padding: 5px 10px; font-size: 12px;">
                        <?= lang('Config.email_smtp_unencrypted_warning') ?>
                    </div>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.email_smtp_timeout'), 'smtp_timeout', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-sm-4 col-md-3 col-lg-2">
                    <?= form_input([
                        'type'  => 'number',
                        'name'  => 'smtp_timeout',
                        'id'    => 'smtp_timeout',
                        'class' => 'form-control input-sm',
                        'value' => $config['smtp_timeout']
                    ]) ?>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.email_smtp_user'), 'smtp_user', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-sm-6 col-md-5 col-lg-4">
                    <div class="input-group">
                        <span class="input-group-addon input-sm">
                            <span class="glyphicon glyphicon-user"></span>
                        </span>
                        <?= form_input([
                            'name'  => 'smtp_user',
                            'id'    => 'smtp_user',
                            'class' => 'form-control input-sm',
                            'value' => $config['smtp_user']
                        ]) ?>
                    </div>
                </div>
            </div>

            <div class="form-group form-group-sm">
                <?= form_label(lang('Config.email_smtp_pass'), 'smtp_pass', ['class' => 'control-label col-xs-3 col-sm-2']) ?>
                <div class="col-xs-9 col-sm-6 col-md-5 col-lg-4">
                    <div class="input-group">
                        <span class="input-group-addon input-sm">
                            <span class="glyphicon glyphicon-asterisk"></span>
                        </span>
                        <input type="password"
                               name="smtp_pass"
                               id="smtp_pass"
                               class="form-control input-sm"
                               placeholder="<?= !empty($smtp_pass_set) ? lang('Config.email_smtp_pass_set') : esc(lang('Config.email_smtp_pass')) ?>"
                               autocomplete="off">
                    </div>
                </div>
            </div>

            <?= form_submit([
                'name'  => 'submit_email',
                'id'    => 'submit_email',
                'value' => lang('Common.submit'),
                'class' => 'btn btn-primary btn-sm pull-right'
            ]) ?>

        </fieldset>
    </div>
<?= form_close() ?>

<script type="text/javascript">
    // Validation and submit handling
    $(document).ready(function() {
        let prev_suggested_port = '';

        const get_suggested_port = function(crypto) {
            if (crypto === 'tls') return '587';
            if (crypto === 'ssl') return '465';
            if (crypto === 'none' || crypto === '') return '25';
            if (crypto === 'auto') return '587';
            return '';
        };

        const update_port_and_warning = function() {
            const crypto = $('#smtp_crypto').val();
            const currentPort = $('#smtp_port').val().trim();
            const suggestedPort = get_suggested_port(crypto);

            if (currentPort === '' || currentPort === prev_suggested_port) {
                $('#smtp_port').val(suggestedPort);
            }
            prev_suggested_port = suggestedPort;

            check_unencrypted_warning();
        };

        const check_unencrypted_warning = function() {
            const crypto = $('#smtp_crypto').val();
            const currentPort = $('#smtp_port').val().trim();

            if ((crypto === 'none' || crypto === '') && currentPort !== '465') {
                $('#unencrypted_warning').show();
            } else {
                $('#unencrypted_warning').hide();
            }
        };

        prev_suggested_port = get_suggested_port($('#smtp_crypto').val());
        $('#smtp_crypto').change(update_port_and_warning);
        $('#smtp_port').on('input change', check_unencrypted_warning);

        const check_protocol = function() {
            if ($('#protocol').val() == 'sendmail') {
                $('#mailpath').prop('disabled', false);
                $('#smtp_host, #smtp_user, #smtp_pass, #smtp_port, #smtp_timeout, #smtp_crypto').prop('disabled', true);
            } else if ($('#protocol').val() == 'smtp') {
                $('#smtp_host, #smtp_user, #smtp_port, #smtp_timeout, #smtp_crypto').prop('disabled', false);
                $('#mailpath').prop('disabled', true);
                $('#smtp_pass').prop('disabled', false);
            } else {
                $('#mailpath, #smtp_host, #smtp_user, #smtp_pass, #smtp_port, #smtp_timeout, #smtp_crypto').prop('disabled', true);
            }
        };

        $('#protocol').change(check_protocol).ready(check_protocol);

        $('#email_config_form').validate($.extend(form_support.handler, {
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    beforeSerialize: function(arr, $form, options) {
                        $('#mailpath, #smtp_host, #smtp_user, #smtp_pass, #smtp_port, #smtp_timeout, #smtp_crypto').prop('disabled', false);
                        return true;
                    },
                    success: function(response) {
                        $.notify({
                            message: response.message
                        }, {
                            type: response.success ? 'success' : 'danger'
                        })
                        // Set back disabled state
                        check_protocol();
                    },
                    dataType: 'json'
                });
            },

            errorLabelContainer: '#email_error_message_box'
        }));
    });
</script>
