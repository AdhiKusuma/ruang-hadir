<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_requests', function (Blueprint $table) {
            $table->date('start_date')->nullable()->index();
            $table->date('end_date')->nullable()->index();
        });
        DB::table('attendance_requests')->orderBy('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                $start = $end = $row->attendance_date;
                if (preg_match('/^Periode:\s*(\d{2}\/\d{2}\/\d{4})\s+s\/d\s+(\d{2}\/\d{2}\/\d{4})/u', $row->reason ?? '', $match)) {
                    try {
                        $from = Carbon::createFromFormat('!d/m/Y', $match[1]);
                        $to = Carbon::createFromFormat('!d/m/Y', $match[2]);
                        if ($from->format('d/m/Y') === $match[1] && $to->format('d/m/Y') === $match[2] && $to->gte($from)) {
                            $start = $from->toDateString();
                            $end = $to->toDateString();
                        }
                    } catch (\Throwable) {}
                }
                DB::table('attendance_requests')->where('id', $row->id)->update(['start_date' => $start, 'end_date' => $end]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendance_requests', fn (Blueprint $table) => $table->dropColumn(['start_date', 'end_date']));
    }
};
