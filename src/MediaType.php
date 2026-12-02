<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

use Pam\TelegramWeb\Support\Payload;

enum MediaType: string
{
    case Photo = 'photo';
    case Video = 'video';
    case VideoNote = 'video_note';
    case Animation = 'animation';
    case Audio = 'audio';
    case Voice = 'voice';
    case Sticker = 'sticker';
    case Document = 'document';
    case Location = 'location';
    case Contact = 'contact';
    case Poll = 'poll';
    case Other = 'other';

    /** Null for no media or a plain link preview. */
    public static function fromMedia(mixed $media): ?self
    {
        $media = Payload::object($media);
        switch ($media['_'] ?? null) {
            case null:
            case 'messageMediaEmpty':
            case 'messageMediaWebPage':
                return null;
            case 'messageMediaPhoto':
                return self::Photo;
            case 'messageMediaGeo':
            case 'messageMediaGeoLive':
            case 'messageMediaVenue':
                return self::Location;
            case 'messageMediaContact':
                return self::Contact;
            case 'messageMediaPoll':
                return self::Poll;
            case 'messageMediaDocument':
                break;
            default:
                return self::Other;
        }
        $kind = self::Document;
        foreach (Payload::objects(Payload::object($media['document'] ?? null)['attributes'] ?? null) as $attribute) {
            $kind = match ($attribute['_'] ?? null) {
                'documentAttributeSticker' => self::Sticker,
                'documentAttributeAnimated' => self::Animation,
                'documentAttributeVideo' => $kind === self::Animation ? $kind
                    : (Payload::flag($attribute, 'round_message') ? self::VideoNote : self::Video),
                'documentAttributeAudio' => Payload::flag($attribute, 'voice') ? self::Voice : self::Audio,
                default => $kind,
            };
            if ($kind === self::Sticker) {
                break;
            }
        }

        return $kind;
    }
}
