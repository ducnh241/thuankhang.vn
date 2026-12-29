<?php

namespace App\Support;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Str;

/**
 * Mã hàng hoá (mã sản phẩm + mã biến thể) theo yêu cầu phần mềm kế toán (21/12/2026): chỉ chữ in hoa không dấu và số
 * (A–Z, 0–9), không ký tự đặc biệt, tối đa 15 ký tự. Một mã chỉ thuộc một mặt hàng: không trùng giữa sản phẩm và biến thể.
 *
 * Người nhập gõ "vitc-1000" / "VITC 1000" → normalize() thành "VITC1000" (bỏ dấu tiếng Việt, khoảng trắng, - . _ /).
 * Mã cũ (có dấu -, dài hơn 15) được đổi hẳn một lần bằng forProduct() trong migration 2026_12_29_000001 (không giữ mã cũ).
 */
class ProductCode
{
    public const MAX = 15;

    public const PATTERN = '/^[A-Z0-9]{1,15}$/';

    public const HINT = 'Chỉ chữ không dấu và số, tối đa 15 ký tự (dấu - . _ và khoảng trắng tự bỏ).';

    /** Chuẩn hoá chuỗi người nhập: in hoa, bỏ dấu, bỏ mọi ký tự không phải chữ / số. Rỗng → null. */
    public static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $code = preg_replace('/[^A-Z0-9]/', '', Str::upper(Str::ascii(trim($value))));

        return $code === '' ? null : $code;
    }

    public static function valid(?string $code): bool
    {
        return $code !== null && preg_match(self::PATTERN, $code) === 1;
    }

    /** Mã đã có mặt hàng khác dùng (sản phẩm hoặc biến thể), bỏ qua chính sản phẩm / biến thể đang sửa. */
    public static function taken(string $code, ?int $ignoreProductId = null, ?int $ignoreVariantId = null): bool
    {
        return Product::withTrashed()->where('sku', $code)->when($ignoreProductId, fn ($q) => $q->whereKeyNot($ignoreProductId))->exists()
            || ProductVariant::where('sku', $code)->when($ignoreVariantId, fn ($q) => $q->whereKeyNot($ignoreVariantId))->exists();
    }

    /**
     * Rút gọn một mã cũ dạng "GRAFINI-THUN-NU-TD" về tối đa $max ký tự: tách theo ký tự không phải chữ / số thành các đoạn,
     * lần lượt bỏ CHỮ CÁI cuối của đoạn có nhiều chữ cái nhất (đoạn đứng trước khi bằng nhau) cho tới khi vừa. Giữ chữ đầu
     * mỗi đoạn và giữ nguyên chữ số (dung tích, khối lượng: VIEN60 → VIE60, không thành VIEN6).
     *
     * @param  list<string>|string  $segments
     */
    public static function shorten(array|string $segments, int $max = self::MAX): string
    {
        $parts = self::segments($segments);
        $letters = fn (string $part) => preg_match_all('/[A-Z]/', $part);
        while (array_sum(array_map('strlen', $parts)) > $max) {
            $pick = null;
            foreach ($parts as $i => $part) {
                if ($letters($part) > 1 && ($pick === null || $letters($part) > $letters($parts[$pick]))) {
                    $pick = $i;
                }
            }
            if ($pick !== null) {
                $parts[$pick] = preg_replace('/[A-Z](?=[^A-Z]*$)/', '', $parts[$pick], 1);

                continue;
            }
            // Mỗi đoạn chỉ còn ≤ 1 chữ cái: cắt cuối đoạn dài nhất, rồi bỏ bớt đoạn cuối
            $longest = 0;
            foreach ($parts as $i => $part) {
                if (strlen($part) > strlen($parts[$longest])) {
                    $longest = $i;
                }
            }
            if (strlen($parts[$longest]) > 1) {
                $parts[$longest] = substr($parts[$longest], 0, -1);
            } else {
                array_pop($parts);
            }
        }

        return implode('', $parts);
    }

    /**
     * Mã mới của một sản phẩm và các biến thể từ mã cũ. Sản phẩm: shorten(mã cũ). Biến thể: mã sản phẩm + phần riêng của
     * biến thể (các đoạn sau phần trùng với mã cũ của sản phẩm, VD "GRAFINI-POLO-NAM" / "GRAFINI-POLO-NAM-DEN-CAM" →
     * DENCAM). Có biến thể dài quá 15 thì phần riêng mỗi biến thể rút còn ≤ 6 ký tự và phần sản phẩm rút cho vừa — mọi
     * biến thể của cùng sản phẩm dùng CHUNG một tiền tố. Biến thể không có mã cũ → null.
     *
     * @param  array<int|string, ?string>  $variantLegacies
     * @return array{0: ?string, 1: array<int|string, ?string>}
     */
    public static function forProduct(?string $productLegacy, array $variantLegacies): array
    {
        $parent = self::segments((string) $productLegacy);
        $productCode = $parent === [] ? null : self::shorten($parent);
        $suffixes = $independent = [];
        foreach ($variantLegacies as $key => $legacy) {
            $own = self::segments((string) $legacy);
            if ($own === []) {
                continue;
            }
            $common = 0;
            while ($productCode !== null && $common < count($parent) && $common < count($own) - 1 && $parent[$common] === $own[$common]) {
                $common++;
            }
            $suffixes[$key] = $common === 0 ? null : array_slice($own, $common);   // null = không chung gốc với sản phẩm
            $independent[$key] = $own;
        }

        $codes = array_map(fn () => null, $variantLegacies);
        $shared = array_filter($suffixes, fn ($s) => $s !== null);
        $fits = $productCode !== null && collect($shared)->every(fn ($s) => strlen($productCode.implode('', $s)) <= self::MAX);
        $tails = $fits ? array_map(fn ($s) => implode('', $s), $shared) : array_map(fn ($s) => self::shorten($s, 6), $shared);
        $prefix = $fits || $shared === [] ? $productCode : self::shorten($parent, self::MAX - max(array_map('strlen', $tails)));
        foreach ($suffixes as $key => $suffix) {
            $codes[$key] = $suffix === null ? self::shorten($independent[$key]) : $prefix.$tails[$key];
        }

        return [$productCode, $codes];
    }

    /** Thêm số thứ tự cuối mã (thay ký tự cuối nếu cần) cho tới khi không trùng trong $used. */
    public static function uniqueIn(string $code, array $used): string
    {
        if (! isset($used[$code])) {
            return $code;
        }
        for ($n = 2; ; $n++) {
            $candidate = substr($code, 0, self::MAX - strlen((string) $n)).$n;
            if (! isset($used[$candidate])) {
                return $candidate;
            }
        }
    }

    /** @return list<string> */
    private static function segments(array|string $value): array
    {
        $raw = is_array($value) ? $value : preg_split('/[^A-Za-z0-9]+/', Str::ascii($value));

        return array_values(array_filter(array_map(fn ($s) => Str::upper((string) $s), $raw), fn ($s) => $s !== ''));
    }
}
