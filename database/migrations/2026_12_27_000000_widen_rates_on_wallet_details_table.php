<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 明細匯率欄位加大：decimal(8,2) 會把 0.0283 存成 0.03，超過 999,999.99 則寫入失敗。
     *
     * 改為 decimal(24,12)：
     * - 12 位小數：手動匯率以倒數送出（1 歐元 = 35.34 台幣 → 0.02829654…），要能還原成輸入值；
     *   以越南盾等小面額幣別為帳本幣別時，匯率約 0.00003，也仍有足夠有效位數。
     * - 12 位整數：容得下美元、科威特第納爾對伊朗里亞爾這類百萬級匯率。
     */
    public function up(): void
    {
        Schema::table('wallet_details', function (Blueprint $table) {
            $table->decimal('rates', 24, 12)->nullable()->comment('unit rates')->change();
        });
    }

    /**
     * 縮回兩位小數會永久失去精度，有這種資料時拒絕執行。
     * 舊版程式可直接搭配加大後的欄位運作，退版時不需要退這個 migration。
     */
    public function down(): void
    {
        $lossy = DB::table('wallet_details')
            ->whereRaw('(rates <> ROUND(rates, 2) OR rates > 999999.99)')
            ->count();

        if ($lossy > 0) {
            throw new RuntimeException("wallet_details 有 {$lossy} 筆匯率無法以兩位小數保存，已停止縮小欄位；退回舊版程式不需要還原此欄位。");
        }

        Schema::table('wallet_details', function (Blueprint $table) {
            $table->decimal('rates', 8, 2)->nullable()->comment('unit rates')->change();
        });
    }
};
