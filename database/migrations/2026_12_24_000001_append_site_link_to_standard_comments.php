<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const NOTICE = 'Кстати, видео по этому объекту можно посмотреть по ссылке: {{site_url}}';

    public function up(): void
    {
        DB::transaction(function (): void {
            $comments = DB::table('standard_comments')->lockForUpdate()->get(['id', 'body']);

            foreach ($comments as $comment) {
                if (str_contains($comment->body, self::NOTICE)) {
                    continue;
                }

                $body = rtrim($comment->body);
                $separator = $body === '' ? '' : (preg_match('/[\p{L}\p{N}]$/u', $body) ? '. ' : ' ');

                DB::table('standard_comments')->where('id', $comment->id)->update([
                    'body' => $body.$separator.self::NOTICE,
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function down(): void
    {
        // Шаблоны могут быть отредактированы вручную после обновления.
    }
};
