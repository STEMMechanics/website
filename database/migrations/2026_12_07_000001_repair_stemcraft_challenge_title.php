<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $option = DB::table('site_options')->where('name', 'stemcraft.monthly-challenge.title');
        $value = $option->value('value');
        if (! is_string($value)) {
            return;
        }

        // Older forms could save the escaped apostrophe again on each submission.
        $title = preg_replace('/&(?:amp;)*(?:#0*39|#x0*27|apos);/i', "'", $value);
        if ($title !== null && $title !== $value) {
            $option->where('value', $value)->update(['value' => $title]);
        }
    }

    public function down(): void
    {
        // Plain text is the intended stored value; there is no encoding to restore.
    }
};
