<?php

use App\Models\LegacyLabel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Через API UNAS нельзя загрузить картинку стикера (ImageUrl отклоняется) —
 * стикеры создаются текстовыми, с цветом фона и текста.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('legacy_labels', function (Blueprint $table): void {
            $table->string('background_color', 9)->default('#333333')->after('sticker_size');
            $table->string('font_color', 9)->default('#FFFFFF')->after('background_color');
        });

        foreach (DB::table('legacy_labels')->get(['id', 'name']) as $label) {
            DB::table('legacy_labels')->where('id', $label->id)->update([
                'background_color' => LegacyLabel::defaultBackground($label->name),
                'sticker_size' => 'medium',
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('legacy_labels', function (Blueprint $table): void {
            $table->dropColumn(['background_color', 'font_color']);
        });
    }
};
