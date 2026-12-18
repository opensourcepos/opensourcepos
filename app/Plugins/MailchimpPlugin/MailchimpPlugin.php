<?php

namespace App\Plugins\MailchimpPlugin;

use App\Libraries\Plugins\BasePlugin;
use App\Models\Appconfig;
use App\Models\Customer;
use App\Plugins\MailchimpPlugin\Enums\SubscriptionStatus;
use App\Plugins\MailchimpPlugin\Libraries\MailchimpLibrary;
use CodeIgniter\Events\Events;
use Config\Services;
use Exception;
use stdClass;

/**
 * Plugin that integrates OSPOS with Mailchimp for customer newsletter subscriptions.
 * Copyright (C) 2026 opensourcepos.org
 */
class MailchimpPlugin extends BasePlugin
{
    private ?MailchimpLibrary $mailchimpLibrary = null;
    private ?array $formattedLists = null;

    private function getMailchimpLibrary(): MailchimpLibrary
    {
        if ($this->mailchimpLibrary === null) {
            $this->mailchimpLibrary = new MailchimpLibrary([
                'api_key' => $this->decryptApiKey($this->getSetting('api_key', '')),
                'list_id' => $this->getSetting('list_id', ''),
            ]);
        }

        return $this->mailchimpLibrary;
    }

    public function getPluginId(): string
    {
        return 'mailchimp';
    }

    public function getPluginName(): string
    {
        return 'Mailchimp';
    }

    public function getPluginDescription(): string
    {
        return lang('MailchimpPlugin.description');
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function registerEvents(): void
    {
        Events::on('customer_saved', $this->onCustomerSaved(...));
        Events::on('customer_deleted', $this->onCustomerDeleted(...));
        Events::on('view:customer_tab_nav', $this->injectMailchimpTabNav(...));
        Events::on('view:customer_tab_panels', $this->injectMailchimpTabPanel(...));
    }

    public function install(): bool
    {
        log_message('info', 'Installing Mailchimp plugin');

        foreach (['api_key', 'list_id'] as $key) {
            if ($this->getSetting($key) === null) {
                $this->setSetting($key, '');
            }
        }

        $this->importLegacyConfig();

        return true;
    }

    private function importLegacyConfig(): void
    {
        if ($this->getSetting('api_key', '') !== '') {
            return;
        }

        $appConfig = model(Appconfig::class);
        $apiKey = $this->decryptLegacyValue($appConfig->get_value('mailchimp_api_key'));

        if ($apiKey === '') {
            return;
        }

        $this->saveSettings([
            'api_key' => $apiKey,
            'list_id' => $this->decryptLegacyValue($appConfig->get_value('mailchimp_list_id')),
        ]);
        $this->log('info', 'Imported legacy Mailchimp configuration');
    }

    private function decryptLegacyValue(string $stored): string
    {
        if ($stored === '') {
            return '';
        }

        try {
            return Services::encrypter()->decrypt($stored);
        } catch (Exception) {
            $this->log('warning', 'Legacy Mailchimp value could not be decrypted and was not imported');
            return '';
        }
    }

    public function uninstall(): bool
    {
        log_message('info', 'Uninstalling Mailchimp plugin');

        return true;
    }

    public function getConfigView(): ?string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'Views' . DIRECTORY_SEPARATOR . 'config';
    }

    public function getSettings(): array
    {
        $apiKey = $this->decryptApiKey($this->getSetting('api_key', ''));

        return [
            'api_key'     => '',
            'api_key_set' => $apiKey !== '',
            'list_id'     => $this->getSetting('list_id', ''),
            'lists'       => $this->getFormattedLists($apiKey),
            'enabled'     => $this->getSetting('enabled', '0'),
        ];
    }

    private function decryptApiKey(string $encryptedKey): string
    {
        if (empty($encryptedKey)) {
            return '';
        }

        try {
            $decoded = base64_decode($encryptedKey, true);
            if ($decoded !== false) {
                return Services::encrypter()->decrypt($decoded);
            }
        } catch (Exception) {
        }

        $this->log('error', 'Stored Mailchimp API key could not be decrypted');
        return '';
    }

    private function getFormattedLists(string $apiKey): array
    {
        if (empty($apiKey)) {
            return [];
        }

        if ($this->formattedLists !== null) {
            return $this->formattedLists;
        }

        $tempLibrary = new MailchimpLibrary(['api_key' => $apiKey]);
        $result = [];

        $lists = $tempLibrary->getLists();
        if (is_array($lists) && !empty($lists['lists']) && is_array($lists['lists'])) {
            foreach ($lists['lists'] as $list) {
                $result[$list['id']] = $list['name'] . ' [' . ($list['stats']['member_count'] ?? 0) . ']';
            }
        }

        return $this->formattedLists = $result;
    }

    public function saveSettings(array $settings): bool
    {
        $normalized = [];

        if (array_key_exists('api_key', $settings)) {
            $rawKey = (string)$settings['api_key'];
            if ($rawKey !== '') {
                $normalized['api_key'] = base64_encode(Services::encrypter()->encrypt($rawKey));
            } elseif ((string)($settings['api_key_changed'] ?? '') === '1') {
                $normalized['api_key'] = '';
            }
        }

        if (array_key_exists('list_id', $settings)) {
            $normalized['list_id'] = (string)$settings['list_id'];
        }

        $this->mailchimpLibrary = null;
        $this->formattedLists = null;

        return $normalized === [] || parent::saveSettings($normalized);
    }

    public function injectMailchimpTabNav(array $data): void
    {
        echo $this->renderView('customer_tab_nav', []);
    }

    public function injectMailchimpTabPanel(array $data): void
    {
        $customerData = $data['customer'] ?? new stdClass();
        $mailchimpData = $this->getMailchimpLibrary()->getMailchimpViewData($customerData);

        $mailchimpInfo = $mailchimpData['mailchimpActivity'] ?? [];
        $viewData = [
            'mailchimpData' => [
                'status'        => SubscriptionStatus::fromApiString($mailchimpInfo['status'] ?? '')?->value ?? 0,
                'vip'           => $mailchimpInfo['vip'] ?? 0,
                'member_rating' => $mailchimpInfo['member_rating'] ?? 0,
                'email_client'  => $mailchimpInfo['email_client'] ?? '',
            ],
            'mailchimpActivity' => [
                'total'     => $mailchimpInfo['total'] ?? 0,
                'last_open' => $mailchimpInfo['last_open'] ?? '',
                'open'      => $mailchimpInfo['open'] ?? 0,
                'click'     => $mailchimpInfo['click'] ?? 0,
                'unopen'    => $mailchimpInfo['unopen'] ?? 0,
            ],
            'subscriptionStatusOptions' => $mailchimpData['subscriptionStatusOptions'] ?? [],
        ];

        echo $this->renderView('customer_tab', $viewData);
    }

    public function onCustomerSaved(array $customerIds): void
    {
        if (!$this->getMailchimpLibrary()->isConfigured()) {
            return;
        }

        $customerModel = new Customer();

        foreach ($customerIds as $customerId) {
            $customer = $customerModel->getInfo($customerId);

            if (empty($customer->consent)) {
                log_message('debug', "Mailchimp sync skipped for customer ID {$customerId}: no consent");
                continue;
            }

            $subscriptionStatus = SubscriptionStatus::tryFrom((int) service('request')->getPost('status'));

            if ($subscriptionStatus === null || $subscriptionStatus === SubscriptionStatus::CLEANED) {
                log_message('debug', "Mailchimp sync skipped for customer ID {$customerId}: no status selected");
                continue;
            }

            $personData = [
                'email'      => $customer->email ?? '',
                'first_name' => $customer->first_name ?? '',
                'last_name'  => $customer->last_name ?? '',
            ];

            $this->getMailchimpLibrary()->synchronizeSubscription(
                $personData,
                ['person_id' => $customerId],
                strtolower($subscriptionStatus->name),
                (bool) service('request')->getPost('vip')
            );
        }
    }

    public function onCustomerDeleted(int $customerId, string $email, array $pluginData = []): void
    {
        if ($email === '' || !$this->getMailchimpLibrary()->isConfigured()) {
            return;
        }

        $customer = new stdClass();
        $customer->person_id = $customerId;
        $customer->email = $email;

        $result = $this->getMailchimpLibrary()->deleteSubscription($customer);

        if ($result === true) {
            log_message('info', "MailchimpPlugin: deleted subscription for customer ID: {$customerId}");
        } elseif (is_array($result) && ($result['status'] ?? 0) === 404) {
            log_message('info', "MailchimpPlugin: no subscription to delete for customer ID: {$customerId}");
        } elseif (is_array($result)) {
            $title = $result['title'] ?? '';
            $status = $result['status'] ?? '';
            $detail = $result['detail'] ?? '';
            log_message('error', "MailchimpPlugin: deleteSubscription API error for customer ID: {$customerId} — {$title} (HTTP {$status}): {$detail}");
        } else {
            log_message('error', "MailchimpPlugin: deleteSubscription transport failure for customer ID: {$customerId}");
        }
    }
}
