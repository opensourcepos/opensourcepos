<?php

namespace App\Plugins\MailchimpPlugin\Controllers;

use App\Controllers\Secure_Controller;
use App\Plugins\MailchimpPlugin\Libraries\MailchimpLibrary;
use CodeIgniter\HTTP\ResponseInterface;

class MailchimpController extends Secure_Controller
{
    public function __construct()
    {
        parent::__construct('plugins');
    }

    /**
     * Gets Mailchimp lists when a valid API key is inserted. Used in App/Plugins/MailchimpPlugin/Views/config.php
     *
     * @noinspection PhpUnused
     */
    public function postCheckMailchimpApiKey(): ResponseInterface
    {
        $lists = $this->getAllMailchimpLists((string) ($this->request->getPost('api_key') ?? ''));
        $success = $lists['error'] === null;

        return $this->response->setJSON([
            'success' => $success,
            'message' => lang('MailchimpPlugin.' . ($lists['error'] ?? 'key_successfully')),
            'lists'   => $lists['lists'],
        ]);
    }

    /**
     * Fetches all the available lists from Mailchimp for the given API key.
     * 'error' is the language key of the failure: key_network_error, key_unsuccessfully or key_no_lists.
     */
    private function getAllMailchimpLists(string $apiKey = ''): array
    {
        $mailchimpLibrary = new MailchimpLibrary(['api_key' => $apiKey]);

        if (!$mailchimpLibrary->hasUsableApiKey()) {
            return ['lists' => [], 'error' => 'key_unsuccessfully'];
        }

        $response = $mailchimpLibrary->getLists();

        if ($response === false) {
            return ['lists' => [], 'error' => 'key_network_error'];
        }

        if (!is_array($response) || (isset($response['status']) && is_int($response['status']) && $response['status'] >= 400)) {
            return ['lists' => [], 'error' => 'key_unsuccessfully'];
        }

        $lists = [];
        foreach ($response['lists'] ?? [] as $list) {
            $lists[$list['id']] = $list['name'] . ' [' . ($list['stats']['member_count'] ?? 0) . ']';
        }

        return ['lists' => $lists, 'error' => $lists === [] ? 'key_no_lists' : null];
    }
}
