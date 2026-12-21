<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Http\Requests\Backend\MemberInfoRequest;
use App\Http\Requests\Backend\MemberReferrerRequest;
use App\Models\AuditLog;
use App\Models\Commission;
use App\Models\Level;
use App\Models\Member;
use App\Models\WalletTransaction;
use App\Services\BinaryTree;
use App\Services\KpiBonus;
use App\Services\LevelEngine;
use App\Support\AffiliateSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Thành viên website (A10): danh sách (tìm theo tên / SĐT / mã, tab trạng thái, lọc cấp), trang chi tiết (thông tin,
 * người giới thiệu, cây F1 / F2), khóa / mở tài khoản (member/lock), sửa người giới thiệu có lý do (member/referrer).
 * Khóa / sửa người giới thiệu ghi một dòng nhật ký kèm lý do (lưu không qua observer để khỏi ghi trùng).
 */
class MemberController extends Controller
{
    public const TABS = ['' => 'Tất cả', 'activated' => 'Đã kích hoạt', 'inactive' => 'Chưa kích hoạt', 'locked' => 'Đang khóa'];

    /** Trang cây nhị phân: số tầng bên dưới [ít nhất, nhiều nhất] và mặc định; màu tag Ant Design theo thứ tự cấp. */
    /** Quyền được xem ảnh mã QR nhận tiền của thành viên (có một trong các quyền này). */
    public const QR_ABILITIES = ['member', 'kyc', 'commission', 'withdrawal'];

    public const TREE_DEPTHS = [2, 6];

    public const TREE_DEFAULT_DEPTH = 4;

    public const LEVEL_COLORS = ['', 'blue', 'cyan', 'green', 'orange', 'magenta', 'geekblue'];

    /** Số F1 hiện tối đa ở trang chi tiết. */
    public const F1_LIMIT = 200;

    public function index(Request $request): View|RedirectResponse
    {
        $levels = Level::ordered()->get();
        $tab = $this->queryString($request, 'tab');
        $levelId = $this->queryString($request, 'level_id');
        $filter = [
            'q' => $this->queryString($request, 'q'),
            'tab' => array_key_exists($tab, self::TABS) ? $tab : '',
            'level_id' => ctype_digit($levelId) && $levels->contains('id', (int) $levelId) ? $levelId : '',
        ];

        $base = Member::query()
            ->when($filter['q'] !== '', function (Builder $query) use ($filter) {
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filter['q']).'%';
                $phone = Member::normalizePhone($filter['q']);
                $query->where(fn ($q) => $q->whereRaw("full_name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("referral_code LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("email LIKE ? ESCAPE '!'", [$like])
                    ->when($phone, fn ($q) => $q->orWhere('phone', $phone)));
            })
            ->when($filter['level_id'] !== '', fn ($q) => $q->where('level_id', (int) $filter['level_id']));

        $counts = [
            '' => (clone $base)->count(),
            'activated' => (clone $base)->whereNotNull('activated_at')->count(),
            'inactive' => (clone $base)->whereNull('activated_at')->count(),
            'locked' => (clone $base)->where('status', Member::STATUS_LOCKED)->count(),
        ];

        $members = (clone $base)
            ->when($filter['tab'] === 'activated', fn ($q) => $q->whereNotNull('activated_at'))
            ->when($filter['tab'] === 'inactive', fn ($q) => $q->whereNull('activated_at'))
            ->when($filter['tab'] === 'locked', fn ($q) => $q->where('status', Member::STATUS_LOCKED))
            ->with(['level:id,name', 'referrer:id,full_name,referral_code'])
            ->withCount('referrals')
            ->orderByDesc('id')
            ->paginate(30)
            ->withQueryString();

        if ($members->isEmpty() && $members->currentPage() > 1) {
            return redirect($members->url($members->lastPage()));
        }

        return view('backend.members.index', compact('members', 'filter', 'counts', 'levels'));
    }

    public function show(Member $member): View
    {
        $member->load(['level', 'referrer.referrer', 'kyc', 'parent'])->loadCount('referrals');
        $f1 = $member->referrals()->with('level:id,name')->withCount('referrals')
            ->orderByDesc('id')->limit(self::F1_LIMIT)->get();
        // F2 = F1 của các F1, nhóm theo F1 để hiện dòng mở rộng
        $f2 = Member::whereIn('referrer_id', $f1->pluck('id'))->with('level:id,name')->orderByDesc('id')->get()->groupBy('referrer_id');

        return view('backend.members.show', [
            'member' => $member,
            'f1' => $f1,
            'f2' => $f2,
            'f2Count' => Member::whereIn('referrer_id', $member->referrals()->select('id'))->count(),
            'firstLevel' => Level::earning()->firstWhere('active', true),
            'orders' => $member->orders()->latest('id')->limit(10)->get(),
            'orderCount' => $member->orders()->count(),
            'legs' => BinaryTree::legs($member),
            'legCarry' => KpiBonus::carryIn($member),
            'wallet' => $member->walletSummary(),
            // Bút toán ví khác hoa hồng (mua hàng bằng ví, nạp, chuyển đi / nhận, chuyển giữa hai ví) — mới nhất trước
            'walletMoves' => $member->walletTransactions()->whereNotIn('type', [WalletTransaction::TYPE_COMMISSION, WalletTransaction::TYPE_SPLIT])
                ->with(['order:id,code', 'topup:id,code', 'counterpart:id,full_name,referral_code'])->limit(10)->get(),
            'levelHistory' => $member->levelHistories()->with(['fromLevel:id,name', 'toLevel:id,name', 'order:id,code'])->limit(20)->get(),
            'nextLevel' => LevelEngine::nextLevel($member),
            'history' => AuditLog::where('auditable_type', Member::class)->where('auditable_id', $member->id)
                ->whereIn('action', ['updated', 'created'])->latest('id')->limit(20)->get(),
        ]);
    }

    /**
     * Cây nhị phân từ thành viên này trở xuống (nút "Xem cây nhị phân" ở trang chi tiết): mỗi node có cấp bậc, nhánh trái /
     * phải, doanh số tháng hiện tại của riêng người đó và của cả nhánh. ?depth = số tầng bên dưới (2–6, mặc định 4).
     */
    public function tree(Request $request, Member $member): View
    {
        $depth = (int) $this->queryString($request, 'depth');
        $depth = $depth >= self::TREE_DEPTHS[0] && $depth <= self::TREE_DEPTHS[1] ? $depth : self::TREE_DEFAULT_DEPTH;
        $member->load(['level', 'parent']);

        return view('backend.members.tree', [
            'member' => $member,
            'depth' => $depth,
            'tree' => BinaryTree::tree($member, $depth),
            // Màu tag theo thứ tự cấp (cấp gốc không màu)
            'levelColors' => Level::ordered()->pluck('id')->values()->flip()->map(fn ($index) => self::LEVEL_COLORS[min($index, count(self::LEVEL_COLORS) - 1)])->all(),
            'levels' => Level::ordered()->get(['id', 'name']),
        ]);
    }

    /**
     * Sổ hoa hồng của một thành viên (nút "Xem sổ hoa hồng" ở trang chi tiết) để đối chiếu: mọi dòng hoa hồng giới thiệu
     * (F1) mà thành viên là người hưởng — đơn, người mua, cấp + tỉ lệ lúc tính, tiền hàng → cơ sở → hoa hồng → chia ví; cả
     * dòng không được nhận kèm lý do. Lọc ?status=credited|skipped; ?view=superseded = các dòng cũ đã được tính lại theo
     * chính sách mới (có cả F2 trước 10/12/2026). Quyền: member hoặc commission.
     */
    public function commissions(Request $request, Member $member): View
    {
        abort_unless($request->user()->canAny(['member', 'commission']), 403);
        $filter = ['view' => $this->queryString($request, 'view'), 'status' => $this->queryString($request, 'status')];
        $filter['view'] = $filter['view'] === 'superseded' ? 'superseded' : '';
        $filter['status'] = array_key_exists($filter['status'], Commission::STATUSES) ? $filter['status'] : '';

        $lines = $member->commissions()->with(['order:id,code', 'buyer:id,full_name', 'walletTransaction:id,commission_id,balance_after'])
            ->when($filter['view'] === 'superseded', fn (Builder $query) => $query->withSuperseded()->whereNotNull('superseded_at'))
            ->when($filter['status'] !== '', fn (Builder $query) => $query->where('status', $filter['status']))
            ->paginate(50)->withQueryString();

        // Dòng cũ đã tính lại → lần tính KẾ TIẾP của chính thành viên này ở cùng đơn (revision lớn hơn gần nhất, kể cả dòng cũng
        // đã bị thay sau đó) — để ghi "thay bằng …" hay "đã thu hồi" (không có lần kế tiếp / lần kế tiếp không được nhận → tiền
        // dòng cũ đã bị trừ lại khỏi ví lúc tính lại). Khóa theo id dòng cũ.
        $replacements = collect();
        if ($filter['view'] === 'superseded' && $lines->isNotEmpty()) {
            $byOrder = $member->commissions()->withSuperseded()->whereIn('order_id', $lines->pluck('order_id')->unique())
                ->reorder('revision')->get()->groupBy('order_id');
            foreach ($lines as $line) {
                $next = $byOrder->get($line->order_id)?->first(fn (Commission $c) => $c->revision > $line->revision);
                if ($next) {
                    $replacements->put($line->id, $next);
                }
            }
        }

        return view('backend.members.commissions', [
            'member' => $member->load('level'),
            'filter' => $filter,
            'wallet' => $member->walletSummary(),
            'feePercent' => AffiliateSettings::get('business_fee_percent'),
            'supersededCount' => $member->commissions()->withSuperseded()->whereNotNull('superseded_at')->count(),
            'lines' => $lines,
            'replacements' => $replacements,
        ]);
    }

    /**
     * Ảnh mã QR nhận tiền của thành viên (đã giải mã) — để kế toán quét khi chi hoa hồng, quản trị đối chiếu với tài khoản
     * ngân hàng trong hồ sơ KYC. Quyền: member, kyc, commission hoặc withdrawal.
     */
    public function qr(Request $request, Member $member): Response
    {
        abort_unless($request->user()->canAny(self::QR_ABILITIES), 403);
        $image = $member->qrImage();
        abort_if($image === null, 404);

        return response($image['contents'], 200, [
            'Content-Type' => $image['mime'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Khóa / mở khóa (action = lock | unlock), lý do không bắt buộc. */
    public function lock(Request $request, Member $member): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:lock,unlock'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $status = $data['action'] === 'lock' ? Member::STATUS_LOCKED : Member::STATUS_ACTIVE;
        if ($member->status === $status) {
            return back()->with('error', $status === Member::STATUS_LOCKED ? 'Tài khoản đã bị khóa từ trước.' : 'Tài khoản đang hoạt động.');
        }

        DB::transaction(function () use ($member, $status, $data) {
            $old = $member->status;
            $member->forceFill(['status' => $status])->saveQuietly();
            AuditLog::record('updated', $member, ['old' => ['status' => $old], 'new' => ['status' => $status]],
                ($status === Member::STATUS_LOCKED ? 'Khóa tài khoản' : 'Mở khóa tài khoản').(! empty($data['reason']) ? '. Lý do: '.trim($data['reason']) : ''));
        });

        return back()->with('success', $status === Member::STATUS_LOCKED ? "Đã khóa tài khoản {$member->full_name}." : "Đã mở khóa tài khoản {$member->full_name}.");
    }

    /**
     * Kích hoạt thủ công (member/activate, bắt buộc lý do) — vd khách đã mua ngoài hệ thống. Thường kích hoạt tự động khi
     * có đơn thanh toán đầu tiên (Step 7). Đặt activated_at, nâng từ cấp gốc lên cấp hưởng hoa hồng thấp nhất đang bật
     * ("Nhân viên"); không đổi doanh số cộng dồn. Một chiều: không có hủy kích hoạt (không hạ cấp).
     */
    public function activate(Request $request, Member $member): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']],
            ['reason.required' => 'Nhập lý do kích hoạt.', 'reason.min' => 'Lý do quá ngắn (ít nhất 5 ký tự).'], ['reason' => 'lý do']);
        if ($member->isActivated()) {
            return back()->with('error', 'Tài khoản đã được kích hoạt từ trước.');
        }

        $level = $member->activateManually('Kích hoạt tài khoản thủ công. Lý do: '.trim($data['reason']));

        return back()->with('success', "Đã kích hoạt tài khoản {$member->full_name}".($level ? " (cấp {$level->name})." : '.'));
    }

    /** Ký tự của mật khẩu ngẫu nhiên: chữ thường + số, bỏ ký tự dễ nhầm (0 / o, 1 / l / i) — dễ đọc, dễ gõ trên điện thoại. */
    public const PASSWORD_LETTERS = 'abcdefghjkmnpqrstuvwxyz';

    public const PASSWORD_DIGITS = '23456789';

    public const PASSWORD_LENGTH = 10;

    /**
     * Đặt lại mật khẩu (member/reset_password, 13/12/2026): sinh chuỗi ngẫu nhiên, lưu (hash), hiện MỘT LẦN cho quản trị sao chép
     * gửi thành viên. Đổi remember_token → các thiết bị đang "ghi nhớ đăng nhập" phải đăng nhập lại; phiên đang mở bị đăng
     * xuất ở lần tải trang kế tiếp (AuthenticateSession so hash mật khẩu). Nhật ký không ghi mật khẩu.
     */
    public function resetPassword(Member $member): RedirectResponse
    {
        $password = self::randomPassword();
        DB::transaction(function () use ($member, $password) {
            $member->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->saveQuietly();
            AuditLog::record('updated', $member, null, 'Đặt lại mật khẩu (mật khẩu ngẫu nhiên, quản trị gửi lại cho thành viên)');
        });

        return redirect()->route('backend.members.show', $member)
            ->with('success', "Đã đặt lại mật khẩu cho {$member->full_name}. Sao chép mật khẩu mới bên dưới để gửi cho thành viên.")
            ->with('member_new_password', ['member_id' => $member->id, 'password' => $password]);
    }

    /** Chuỗi ngẫu nhiên PASSWORD_LENGTH ký tự, có ít nhất 1 chữ và 1 số (đúng luật mật khẩu thành viên: ≥ 8 ký tự, có chữ + số). */
    public static function randomPassword(): string
    {
        $all = self::PASSWORD_LETTERS.self::PASSWORD_DIGITS;
        $chars = [
            self::PASSWORD_LETTERS[random_int(0, strlen(self::PASSWORD_LETTERS) - 1)],
            self::PASSWORD_DIGITS[random_int(0, strlen(self::PASSWORD_DIGITS) - 1)],
        ];
        while (count($chars) < self::PASSWORD_LENGTH) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        // Xáo trộn bằng random_int (Fisher–Yates) để vị trí chữ / số không cố định
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    /**
     * Sửa thông tin (member/edit, 14/12/2026): họ tên, số điện thoại (tên đăng nhập), email — bắt buộc lý do, nhật ký ghi
     * giá trị cũ → mới. Đổi SĐT thì thành viên đăng nhập bằng số mới từ lần sau (phiên đang mở giữ nguyên). Họ tên trong hồ
     * sơ KYC (theo CCCD), tên / SĐT người nhận đã lưu trên đơn hàng cũ không đổi theo.
     */
    public function updateInfo(MemberInfoRequest $request, Member $member): RedirectResponse
    {
        $data = $request->safe()->only(self::INFO_FIELDS);
        $old = $member->only(self::INFO_FIELDS);
        $changed = array_keys(array_filter($data, fn ($value, $key) => $value !== $old[$key], ARRAY_FILTER_USE_BOTH));
        if (! $changed) {
            return redirect()->route('backend.members.show', $member)->with('error', 'Không có thông tin nào thay đổi.');
        }

        DB::transaction(function () use ($member, $data, $old, $changed, $request) {
            $member->forceFill(array_intersect_key($data, array_flip($changed)))->saveQuietly();
            $labels = array_map(fn ($key) => self::INFO_LABELS[$key].': '.($old[$key] ?? '—').' → '.($data[$key] ?? '—'), $changed);
            AuditLog::record('updated', $member,
                ['old' => array_intersect_key($old, array_flip($changed)), 'new' => array_intersect_key($data, array_flip($changed))],
                'Sửa thông tin thành viên ('.implode('; ', $labels).'). Lý do: '.$request->validated('reason'));
        });

        $message = 'Đã cập nhật '.implode(', ', array_map(fn ($key) => mb_strtolower(self::INFO_LABELS[$key]), $changed)).'.';
        if (in_array('phone', $changed, true)) {
            $message .= " Thành viên đăng nhập bằng số mới {$member->phone} từ lần sau — hãy báo cho thành viên.";
        }

        return redirect()->route('backend.members.show', $member)->with('success', $message);
    }

    /** Trường sửa được ở thẻ "Sửa thông tin" và nhãn hiển thị trong nhật ký. */
    private const INFO_FIELDS = ['full_name', 'phone', 'email'];

    private const INFO_LABELS = ['full_name' => 'Họ tên', 'phone' => 'Số điện thoại', 'email' => 'Email'];

    /** Sửa người giới thiệu (bắt buộc lý do). Chỉ ảnh hưởng hoa hồng các đơn thanh toán sau thời điểm sửa. */
    public function updateReferrer(MemberReferrerRequest $request, Member $member): RedirectResponse
    {
        $new = $request->newReferrer();
        $label = fn (?Member $m) => $m ? "{$m->full_name} ({$m->referral_code})" : 'Không có';

        DB::transaction(function () use ($member, $new, $label, $request) {
            $old = $member->referrer;
            $member->forceFill(['referrer_id' => $new?->id])->saveQuietly();
            AuditLog::record('updated', $member,
                ['old' => ['referrer_id' => $old?->id, 'referrer' => $label($old)], 'new' => ['referrer_id' => $new?->id, 'referrer' => $label($new)]],
                'Sửa người giới thiệu. Lý do: '.$request->validated('reason'));
        });

        return redirect()->route('backend.members.show', $member)->with('success', 'Đã đổi người giới thiệu thành '.$label($new).'.');
    }
}
