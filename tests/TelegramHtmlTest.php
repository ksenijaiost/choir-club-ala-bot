<?php

declare(strict_types=1);

namespace App\Tests;

use App\Telegram\TelegramHtml;
use PHPUnit\Framework\TestCase;
use SergiX44\Nutgram\Telegram\Types\Message\MessageEntity;

final class TelegramHtmlTest extends TestCase
{
    public function testFromEntitiesBoldAndLink(): void
    {
        $text = 'Ссылка 2ГИС';
        $bold = new MessageEntity(type: 'bold', offset: 7, length: 4);
        $link = new MessageEntity(type: 'text_link', offset: 7, length: 4, url: 'https://2gis.kz');

        $html = TelegramHtml::fromEntities($text, [$bold, $link]);
        self::assertStringContainsString('<b>', $html);
        self::assertStringContainsString('https://2gis.kz', $html);
        self::assertStringContainsString('2ГИС', $html);
    }
}