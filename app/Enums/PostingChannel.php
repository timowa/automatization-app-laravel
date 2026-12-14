<?php

declare(strict_types=1);

namespace App\Enums;

enum PostingChannel: string
{
    case VK = 'vk';
    case OK = 'ok';

    public function label(): string
    {
        return config("posting.channels.{$this->value}.label");
    }
}
