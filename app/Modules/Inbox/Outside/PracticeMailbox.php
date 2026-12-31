<?php

namespace App\Modules\Inbox\Outside;

use App\Modules\Inbox\Contracts\Mailbox;
use App\Modules\Inbox\InboxFailed;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\InboxLine;

/** A stand-in for local work. Nothing leaves this computer. Three words make it fail, to see what the page says. */
final class PracticeMailbox implements Mailbox
{
    public function send(InboxLine $line, Chat $chat, string $text, string $key): string
    {
        foreach (['#closed' => 'closed', '#money' => 'money', '#away' => 'away', '#unsure' => 'unsure'] as $word => $why) {
            if (str_contains($text, $word)) {
                throw new InboxFailed($why);
            }
        }

        return "practice-$key";
    }

    public function picture(InboxLine $line, string $from): string
    {
        $picture = imagecreatetruecolor(900, 1200) ?: throw new InboxFailed('away');
        imagefill($picture, 0, 0, (int) imagecolorallocate($picture, 178, 92, 74));
        imagefilledrectangle($picture, 90, 90, 810, 1110, (int) imagecolorallocate($picture, 226, 178, 92));
        ob_start();
        imagejpeg($picture);

        return (string) ob_get_clean();
    }

    public function nameOf(InboxLine $line, string $person): ?string
    {
        $names = ['Nusrat Jahan', 'Tania Akter', 'Rumana Islam', 'Farzana Haque', 'Shirin Sultana'];

        return $line->place === 'messenger' ? $names[crc32($person) % count($names)] : null;
    }
}
