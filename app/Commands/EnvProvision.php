<?php

namespace App\Commands;

use App\Libraries\CI3SecretConverter;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Exception;
use RuntimeException;

/**
 * Idempotent startup provisioning of the encryption + throttle keys.
 *
 * In bare-metal deployments the web runtime can auto-provision keys inline
 * (see checkEncryption()/checkThrottleEncryption(), gated by .env
 * writability). In Docker/Compose deployments .env is typically mounted
 * read-only, so keys are minted here at container start via
 * `php spark env:provision`. For legacy CI3 deployments this command
 * also re-encrypts stored CI3 secrets to the CI4 cipher (shared
 * implementation with the interactive ConvertToCI4 migration).
 */
class EnvProvision extends BaseCommand
{
    /**
     * The command's group.
     *
     * @var string
     */
    protected $group = 'Environment';

    protected $name = 'env:provision';

    protected $usage = 'env:provision';

    protected $description = 'Ensures the encryption and throttle keys are provisioned and converts any legacy CI3-encrypted secrets.';

    public function run(array $params): void
    {
        helper('security');

        $throttleEnvKey = getenv('THROTTLE_KEY');

        if ($throttleEnvKey !== false && $throttleEnvKey !== '') {
            CLI::write('throttle.key       : THROTTLE_KEY is set; provisioning skipped', 'green');
        } else {
            $throttleKey = provisionThrottleKey();
            CLI::write('throttle.key       : ' . ($throttleKey !== '' ? 'present' : 'MISSING'), 'green');
        }

        $encryptionConfig = config('Encryption');
        $key = (string) ($encryptionConfig->key ?? '');

        if ($key !== '' && strlen($key) >= 64) {
            CLI::write('encryption.key     : CI4 key already present', 'green');
            $this->makeEnvReadableByWebServer();
            CLI::newLine();

            return;
        }

        $converter = new CI3SecretConverter();

        if ($key !== '' && strlen($key) < 64) {
            // DB read, safe outside the .env lock.
            $plain   = $converter->decryptAll($key);
            $hasData = $this->anyNonEmpty($plain);

            // Backup -> rotate -> re-encrypt -> verify -> persist under a single .env lock.
            rotateEncryptionKeyTransaction($key, static function () use ($plain, $hasData, $converter): void {
                $encrypted = $converter->encryptAll($plain);

                if (array_diff_assoc($plain, $converter->verifyAll($encrypted)) !== []) {
                    throw new RuntimeException('Failed to verify converted encryption data.');
                }

                if ($hasData) {
                    $converter->saveAll($encrypted);
                }
            });

            CLI::write('encryption.key     : rotated CI3 -> CI4 key', 'green');
            if ($hasData) {
                CLI::write('legacy secrets     : converted and verified to CI4 cipher', 'green');
            }
        } else {
            // Fresh key (no old key to decrypt): a single atomic write suffices;
            // the transaction wrapper still serialises it against other workers.
            rotateEncryptionKeyTransaction(null, static function (): void {});

            CLI::write('encryption.key     : new CI4 key generated', 'green');

            if ($this->legacySecretsPresent()) {
                CLI::write('legacy secrets     : WARNING - stored CI3 secrets found but no CI3 key to decrypt them; they could not be recovered', 'yellow');
            }
        }

        $this->makeEnvReadableByWebServer();

        CLI::newLine();
        CLI::write('env:provision complete.', 'green');
        CLI::newLine();
    }

    private function makeEnvReadableByWebServer(): void
    {
        $envPath = config('SecurityEnv')->envPath;

        // Opt-in: only repair ownership when the deployment names the web
        // server's group (the bundled docker-compose.yml sets www-data).
        // Other installs may use a different PHP-FPM group, so leave their
        // .env ownership and mode untouched.
        $group = getenv('OSPOS_ENV_GROUP');

        if ($group === false || $group === '' || !is_file($envPath) || !function_exists('chgrp')) {
            return;
        }

        // Only tighten to 0640 if the group change succeeded.
        if (@chgrp($envPath, $group)) {
            @chmod($envPath, 0640);
        }
    }

    /**
     * @param array<string, string> $plain
     */
    private function anyNonEmpty(array $plain): bool
    {
        foreach ($plain as $value) {
            if ((string) $value !== '') {
                return true;
            }
        }

        return false;
    }

    private function legacySecretsPresent(): bool
    {
        try {
            $appConfig = model('Appconfig');
        } catch (Exception) {
            return false;
        }

        foreach (CI3SecretConverter::LEGACY_KEYS as $col) {
            try {
                if ($appConfig->get_value($col) !== '') {
                    return true;
                }
            } catch (Exception) {
                return false;
            }
        }

        return false;
    }
}
