<?php

declare(strict_types=1);

namespace App\Plugins\WhatsAppPlugin\Tests;

use App\Plugins\WhatsAppPlugin\Libraries\OutboundMessage;
use CodeIgniter\Test\CIUnitTestCase;

final class OutboundMessageTest extends CIUnitTestCase
{
    public function testConstruct_DefaultsStatusToFailed(): void
    {
        $message = new OutboundMessage('15550001111', 'text');

        $this->assertSame('failed', $message->status);
        $this->assertNull($message->waMessageId);
        $this->assertNull($message->error);
    }

    public function testToArray_MapsEveryLogColumn(): void
    {
        $message              = new OutboundMessage('15550001111', 'document', 'Your invoice', 7);
        $message->mediaId     = 'media-1';
        $message->filename    = 'invoice.pdf';
        $message->waMessageId = 'wamid.1';
        $message->status      = 'sent';

        $this->assertSame([
            'person_id'     => 7,
            'phone'         => '15550001111',
            'direction'     => 'out',
            'type'          => 'document',
            'body'          => 'Your invoice',
            'media_id'      => 'media-1',
            'filename'      => 'invoice.pdf',
            'wa_message_id' => 'wamid.1',
            'status'        => 'sent',
            'error'         => null,
        ], $message->toArray());
    }

    public function testToArray_AlwaysMarksMessageAsOutbound(): void
    {
        $this->assertSame('out', (new OutboundMessage('1', 'text'))->toArray()['direction']);
    }
}
