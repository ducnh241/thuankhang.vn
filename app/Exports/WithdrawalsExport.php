<?php

namespace App\Exports;

use App\Models\Withdrawal;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Danh sách lệnh rút (nút "Xuất Excel" ở backend/withdrawal, quyền withdrawal/export) theo đúng tab + từ khóa đang xem — dùng
 * tab "Chờ chuyển khoản" để chuyển hàng loạt. Số tài khoản / SĐT ghi dạng chữ (giữ số 0 đầu), số tiền dạng số.
 */
class WithdrawalsExport extends BaseExport implements FromQuery, WithColumnFormatting, WithColumnWidths, WithTitle
{
    public function __construct(private readonly Builder $withdrawals) {}

    public function query(): Builder
    {
        return (clone $this->withdrawals)->with('member:id,full_name,phone,referral_code');
    }

    public function title(): string
    {
        return 'Lệnh rút';
    }

    public function headings(): array
    {
        return ['Mã lệnh', 'Ngày tạo', 'Thành viên', 'Số điện thoại', 'Mã giới thiệu', 'Ngân hàng', 'Số tài khoản', 'Chủ tài khoản',
            'Số tiền (đ)', 'Nội dung chuyển khoản', 'Trạng thái', 'Mã giao dịch', 'Ngày chuyển'];
    }

    /** @param  Withdrawal  $withdrawal */
    public function map(mixed $withdrawal): array
    {
        return [
            $withdrawal->code,
            $withdrawal->created_at?->format('d/m/Y H:i'),
            $withdrawal->member?->full_name,
            (string) $withdrawal->member?->phone,
            $withdrawal->member?->referral_code,
            $withdrawal->bank_name,
            (string) $withdrawal->bank_account_number,
            $withdrawal->bank_account_name,
            (int) $withdrawal->amount,
            $withdrawal->code,
            $withdrawal->statusLabel(),
            $withdrawal->payment_reference,
            $withdrawal->paid_at?->format('d/m/Y H:i'),
        ];
    }

    public function columnFormats(): array
    {
        return ['I' => '#,##0'];
    }

    public function columnWidths(): array
    {
        return ['A' => 14, 'B' => 17, 'C' => 26, 'D' => 14, 'E' => 13, 'F' => 18, 'G' => 20, 'H' => 26, 'I' => 14, 'J' => 20, 'K' => 24, 'L' => 20, 'M' => 17];
    }
}
