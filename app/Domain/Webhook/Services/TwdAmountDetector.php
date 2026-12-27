<?php

declare(strict_types=1);

namespace App\Domain\Webhook\Services;

/**
 * 判斷外幣帳本的記帳訊息是否明寫「金額是台幣」，例如「300 台幣」「NT$300」。
 * 拿不準（同時寫了別的幣別、「台幣」屬於標題或換匯內容）一律回 false，由帳本幣別決定。
 */
final class TwdAmountDetector
{
    private const TWD = '(?:新?[台臺][幣币]|(?<![a-z])(?:twd|ntd|nt)(?![a-z]))';

    private const NUMBER = '(?:[0-9][0-9,.]*|[零〇一二兩两三四五六七八九十百千萬万壹貳贰叁參参肆伍陸陆柒捌玖拾佰仟]+)';

    private const MONEY_UNIT = '(?:[元圓圆塊块][錢钱整]?)';

    private const PUNCTUATION = '[\s:,、.()$~=\-–—]';

    private const FOREIGN = '[¥￥€£₩฿円]|us\$|[日美歐欧港韓韩澳加紐纽]元|日[圓圆]|美金|[日港韓韩泰澳加紐纽][幣币]|人民[幣币]|新加坡[幣币]|泰[銖铢]|英[鎊镑]|越南盾';

    private const FOREIGN_CODES = 'jpy|yen|usd|eur|euros?|gbp|hkd|krw|cny|rmb|thb|aud|cad|sgd|nzd|vnd|chf|myr|php|idr';

    public static function matches(string $raw, string $walletUnit): bool
    {
        // 全形英數與符號轉半形，後面只需處理一種寫法
        $text = mb_strtolower(mb_convert_kana($raw, 'as'));

        $codes = self::FOREIGN_CODES.'|'.preg_quote(mb_strtolower($walletUnit), '/');
        if (self::has(self::FOREIGN."|(?<![a-z])(?:{$codes})(?![a-z])|不是|並非|非".self::TWD, $text)) {
            return false;
        }

        $twd = self::TWD;
        $number = self::NUMBER;
        $unit = self::MONEY_UNIT;
        $punctuation = self::PUNCTUATION;

        // 「台幣」屬於換匯或標題用語，不是在標示金額：換台幣、換 1000 台幣、台幣換匯、300 台幣手續費
        $text = (string) preg_replace([
            "/[換换兌兑][匯汇]?[成到了]?\s*(?:{$number}\s*{$unit}?\s*)?{$twd}/u",
            "/{$twd}\s*(?:[換换][匯汇錢钱鈔钞]|[兌兑]|[匯汇][率差兌兑]|商(?!品))/u",
            "/(?<=\s){$twd}(?:手[續续][費费]|[帳账][戶户])/u",
        ], '※', $text);

        // 「1000 元（台幣 210）」有兩個金額，不知道要記哪一個
        if (self::has("{$number}k?\s*{$unit}{$punctuation}*{$twd}{$punctuation}*{$number}", $text)) {
            return false;
        }

        $approximately = '(?:大[約约概]|[約约]|差不多|[總总]?共|[合總总][計计])';

        // 後者排除「買 2 台幣錢包 500」：前面的數字不是金額
        return self::has("{$twd}(?:{$punctuation}|{$approximately})*[0-9零〇一二兩两三四五六七八九十百千萬万壹貳贰叁參参肆伍陸陆柒捌玖拾佰仟]", $text)
            || self::has("{$number}k?(?:{$punctuation}|{$unit})*{$twd}(?!\p{Han}[^0-9]*[0-9][0-9,.]*\s*{$unit}?\s*$)", $text);
    }

    private static function has(string $pattern, string $text): bool
    {
        return preg_match('/'.$pattern.'/u', $text) === 1;
    }
}
