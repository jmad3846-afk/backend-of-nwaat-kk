<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('tickets')->whereNull('security_code')->orderBy('id')->eachById(function (object $ticket): void {
            $code = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
            DB::table('tickets')->where('id', $ticket->id)->update([
                'security_code' => Crypt::encryptString($code),
                'security_code_hash' => Hash::make($code),
            ]);
        });
    }

    public function down(): void
    {
        // The original application did not retain printable codes, so there
        // is no safe value to restore here. Existing hashes remain valid.
    }
};
