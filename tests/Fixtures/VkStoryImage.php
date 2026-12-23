<?php

declare(strict_types=1);

namespace Tests\Fixtures;

final class VkStoryImage
{
    public static function temporary(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'vk-story-');
        imagejpeg(imagecreatetruecolor(8, 8), $path);

        return $path;
    }
}
