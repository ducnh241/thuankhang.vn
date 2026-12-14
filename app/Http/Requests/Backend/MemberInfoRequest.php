<?php

namespace App\Http\Requests\Backend;

use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Sửa thông tin thành viên ở trang quản trị (14/12/2026, quyền member/edit): họ tên, số điện thoại (tên đăng nhập), email
 * (tuỳ chọn), bắt buộc lý do. Chuẩn hóa như lúc đăng ký: SĐT về dạng 0xxxxxxxxx, họ tên gọn khoảng trắng, email chữ
 * thường; SĐT / email không trùng thành viên khác.
 */
class MemberInfoRequest extends FormRequest
{
    public function rules(): array
    {
        /** @var Member $member */
        $member = $this->route('member');

        return [
            'full_name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'max:20', Rule::unique('members', 'phone')->ignore($member->id)],
            'email' => ['nullable', 'string', 'email', 'max:150', Rule::unique('members', 'email')->ignore($member->id)],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return ['full_name' => 'họ tên', 'phone' => 'số điện thoại', 'email' => 'email', 'reason' => 'lý do'];
    }

    public function messages(): array
    {
        return [
            'full_name.required' => 'Nhập họ tên.',
            'full_name.max' => 'Họ tên tối đa 100 ký tự.',
            'phone.required' => 'Nhập số điện thoại.',
            'phone.unique' => 'Số điện thoại này đã là tài khoản của thành viên khác.',
            'email.email' => 'Email không hợp lệ.',
            'email.unique' => 'Email này đã được dùng cho thành viên khác.',
            'reason.required' => 'Nhập lý do sửa thông tin.',
            'reason.min' => 'Lý do quá ngắn (ít nhất 5 ký tự).',
        ];
    }

    protected function prepareForValidation(): void
    {
        $data = [];
        if (is_string($phone = $this->input('phone'))) {
            $data['phone'] = Member::normalizePhone($phone) ?? trim($phone);
        }
        if (is_string($name = $this->input('full_name'))) {
            $data['full_name'] = trim(preg_replace('/\s+/u', ' ', $name));
        }
        if (is_string($email = $this->input('email'))) {
            $data['email'] = trim($email) === '' ? null : Str::lower(trim($email));
        }
        if (is_string($reason = $this->input('reason'))) {
            $data['reason'] = trim($reason);
        }
        $this->merge($data);
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if (! $validator->errors()->has('phone') && Member::normalizePhone($this->input('phone')) === null) {
                $validator->errors()->add('phone', 'Số di động không hợp lệ (10 số, bắt đầu bằng 03, 05, 07, 08, 09).');
            }
        }];
    }
}
