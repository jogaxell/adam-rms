<?php
/*
 * Free text lines (fork): checks a line's fields as sent and returns them as projectsFreeLines columns. Fields that
 * weren't sent keep $existing's values (a new line gets the defaults). Used by save.php and editMany.php.
 *
 * @return array ["data" => [column => value]] or ["error" => message]
 */
use Money\Currencies\ISOCurrencies;
use Money\Parser\DecimalMoneyParser;

function freeLineValues($input, $existing, $currencyCode)
{
    $has = fn($key) => array_key_exists($key, $input) and $input[$key] !== null;
    $data = [
        "projectsFreeLines_name" => $existing['projectsFreeLines_name'] ?? null,
        "projectsFreeLines_quantity" => $existing['projectsFreeLines_quantity'] ?? '1',
        "projectsFreeLines_unitPrice" => (int) ($existing['projectsFreeLines_unitPrice'] ?? 0),
        "projectsFreeLines_discount" => $existing['projectsFreeLines_discount'] ?? '0',
        "projectsFreeLines_comment" => $existing['projectsFreeLines_comment'] ?? null,
        "projectsFreeLines_mass" => $existing['projectsFreeLines_mass'] ?? null,
    ];
    if ($has('name') or !$existing) {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' or mb_strlen($name) > 200) return ["error" => "Please give the line a text (up to 200 characters)"];
        $data['projectsFreeLines_name'] = $name;
    }
    if ($has('quantity')) {
        $quantity = trim(str_replace(',', '.', (string) $input['quantity']));
        if ($quantity === '' and !$existing) $quantity = '1';
        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $quantity) or (float) $quantity <= 0) return ["error" => "The amount must be a number above 0, e.g. 2 or 1.5"];
        $data['projectsFreeLines_quantity'] = $quantity;
    }
    if ($has('unitPrice')) {
        $price = trim(str_replace(',', '.', (string) $input['unitPrice']));
        if ($price === '') $data['projectsFreeLines_unitPrice'] = 0;
        else {
            if (!preg_match('/^-?\d{1,9}(\.\d{1,2})?$/', $price)) return ["error" => "The price must be an amount, e.g. 120 or 49.90"];
            try {
                $data['projectsFreeLines_unitPrice'] = (int) (new DecimalMoneyParser(new ISOCurrencies()))->parse($price, $currencyCode)->getAmount();
            } catch (Exception $e) {
                return ["error" => "The price must be an amount, e.g. 120 or 49.90"];
            }
        }
    }
    if ($has('discount')) {
        $discount = trim(str_replace([',', '%'], ['.', ''], (string) $input['discount']));
        if ($discount === '') $discount = '0';
        if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $discount) or (float) $discount > 100) return ["error" => "The discount must be a percentage from 0 to 100"];
        $data['projectsFreeLines_discount'] = $discount;
    }
    if ($has('comment')) {
        $comment = trim((string) $input['comment']);
        if (mb_strlen($comment) > 500) return ["error" => "The comment can be up to 500 characters"];
        $data['projectsFreeLines_comment'] = $comment === '' ? null : $comment;
    }
    if ($has('mass')) {
        $mass = trim(str_replace(',', '.', (string) $input['mass']));
        if ($mass !== '' and !preg_match('/^\d{1,8}(\.\d{1,2})?$/', $mass)) return ["error" => "The mass must be a number of kg, e.g. 12.5"];
        $data['projectsFreeLines_mass'] = $mass === '' ? null : $mass;
    }
    return ["data" => $data];
}

/** Moves the finance cache by what a line adds (or, with $subtract, by what it took): price, discount and mass */
function freeLineCacheAdjust($cacher, $line, $currencyCode, $subtract = false)
{
    $totals = projectFinance::freeLineTotals($line, $currencyCode);
    $cacher->adjust('projectsFinanceCache_equipmentSubTotal', $totals['price'], $subtract);
    $cacher->adjust('projectsFinanceCache_equiptmentDiscounts', $totals['price']->subtract($totals['discountPrice']), $subtract);
    $cacher->adjust('projectsFinanceCache_mass', $line['projectsFreeLines_mass'] === null ? 0.0 : round((float) $line['projectsFreeLines_mass'] * (float) $line['projectsFreeLines_quantity'], 2), $subtract);
}
