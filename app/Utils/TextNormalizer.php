<?php

namespace App\Utils;

class TextNormalizer
{
    /**
     * نرمالाइز متن فارسی / عربی برای جستجو و ذخیره:
     * - حذف دiakritik (تشکیلات)
     * - نرمال کاراکترهای الف/الفبا (الف، آ، أ، إ -> الف)
     * - normalization yeh (ي -> ی) و kaf (ك -> ک)
     * - حذف حروف غیردیدنی و فاصله‌های اضافی
     */
    public static function normalize(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = (string) $text;

        // حذف Chars تشكيلات (tashkeel/diacritics) U+064B..U+0652
        $text = preg_replace('/[\x{064B}-\x{0652}]/u', '', $text);

        // الف‌های با همزه و الف ممد -> الف ساده
        $text = str_replace(['آ', 'أ', 'إ', 'ٱ'], 'ا', $text);

        // ي عربی -> ي فارسی
        $text = str_replace('ي', 'ی', $text);

        // ک عربی -> ک فارسی
        $text = str_replace('ك', 'ک', $text);

        // ه ماربوته -> ه (اختیاری، بسته بهneed)
        $text = str_replace('ة', 'ه', $text);

        // حذف کاراکترهای کنترلی غیرdidney
        $text = preg_replace('/[\x00-\x1F\x7F]/u', '', $text);

        // collapse whitespace و trim
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = trim($text);

        return $text === '' ? null : $text;
    }

    /**
     * نرمالiseer یک آرایه از مقادیر رشته‌ای (مثل fillable)
     */
    public static function normalizeArray(array $data, array $fields): array
    {
        foreach ($fields as $field) {
            if (isset($data[$field]) && is_string($data[$field])) {
                $data[$field] = self::normalize($data[$field]);
            }
        }

        return $data;
    }
}
