<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rút tiền (Step 9, 14/12/2026): lệnh rút từ ví rút tiền về tài khoản ngân hàng đã duyệt KYC.
 *   - withdrawals: mã lệnh (RUT + 8 ký tự), số tiền, trạng thái, ảnh chụp tài khoản ngân hàng lúc tạo lệnh, người / lúc duyệt,
 *     lý do từ chối, mã giao dịch chuyển khoản khi đã chuyển.
 *   - wallet_transactions.withdrawal_id: bút toán trừ ví khi tạo lệnh (withdraw) và hoàn ví khi từ chối / hủy (withdraw_refund).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('withdrawals', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique()->comment('Mã lệnh rút = nội dung chuyển khoản trả thành viên');
            $table->foreignId('member_id')->constrained('members')->restrictOnDelete();
            $table->bigInteger('amount')->comment('Số tiền rút = số chuyển cho thành viên (thuế đã khấu trừ lúc nhận hoa hồng)');
            $table->string('status', 20)->default('pending')->index();
            $table->string('bank_code', 20)->comment('Ảnh chụp từ hồ sơ KYC đã duyệt lúc tạo lệnh');
            $table->string('bank_name', 100);
            $table->string('bank_account_number', 50);
            $table->string('bank_account_name', 150);
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->comment('Lúc duyệt hoặc từ chối');
            $table->string('reject_reason', 300)->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->string('payment_reference', 100)->nullable()->unique()->comment('Mã giao dịch ngân hàng khi chuyển tiền cho thành viên');
            $table->string('payment_note', 300)->nullable();
            $table->timestamp('cancelled_at')->nullable()->comment('Thành viên tự hủy lệnh chờ duyệt');
            $table->timestamps();

            $table->index(['member_id', 'id']);
        });

        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->foreignId('withdrawal_id')->nullable()->after('topup_id')->constrained('withdrawals')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('wallet_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('withdrawal_id');
        });
        Schema::dropIfExists('withdrawals');
    }
};
