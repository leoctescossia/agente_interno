<?php

namespace App\Domain\Conversation;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/** Normalização de telefone para E.164 (disponível para os chamadores via API). */
final class PhoneNormalizer
{
    /**
     * @return array{valid: bool, e164: string|null, type: string|null, region: string|null}
     */
    public function normalize(string $number, string $region = 'BR'): array
    {
        $util = PhoneNumberUtil::getInstance();

        try {
            $parsed = $util->parse($number, $region);
        } catch (NumberParseException) {
            return ['valid' => false, 'e164' => null, 'type' => null, 'region' => null];
        }

        if (! $util->isValidNumber($parsed)) {
            return ['valid' => false, 'e164' => null, 'type' => null, 'region' => $util->getRegionCodeForNumber($parsed)];
        }

        $type = match ($util->getNumberType($parsed)) {
            PhoneNumberType::MOBILE => 'mobile',
            PhoneNumberType::FIXED_LINE => 'fixed_line',
            default => 'other',
        };

        return [
            'valid' => true,
            'e164' => $util->format($parsed, PhoneNumberFormat::E164),
            'type' => $type,
            'region' => $util->getRegionCodeForNumber($parsed),
        ];
    }
}
