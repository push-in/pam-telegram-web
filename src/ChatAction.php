<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

/** What the other side sees under your name for a few seconds ("typing…"). */
enum ChatAction: string
{
    case Typing = 'sendMessageTypingAction';
    case UploadPhoto = 'sendMessageUploadPhotoAction';
    case UploadVideo = 'sendMessageUploadVideoAction';
    case UploadDocument = 'sendMessageUploadDocumentAction';
    case RecordVoice = 'sendMessageRecordAudioAction';
    case ChooseSticker = 'sendMessageChooseStickerAction';
    case Cancel = 'sendMessageCancelAction';
}
