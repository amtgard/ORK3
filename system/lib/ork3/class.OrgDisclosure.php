<?php

/**
 * Pure disclosure rules for org-structure public pages: whose real name and
 * which email may be shown. No DB access.
 */
class OrgDisclosure
{
    /**
     * @param int|null $consent null = unset, 0 = never share, 1 = share
     * @return array{primary:string,secondary:string,real_shown:bool}
     */
    public static function ResolveName(string $persona, string $given, string $surname, ?int $consent, bool $publicOffice): array
    {
        $shared = $consent === null ? $publicOffice : ($consent === 1);
        $real = trim(trim($given) . ' ' . trim($surname));
        $persona = trim($persona);
        if ($shared && $real !== '') {
            if ($persona !== '') {
                return ['primary' => $persona, 'secondary' => $real, 'real_shown' => true];
            }
            return ['primary' => $real, 'secondary' => '', 'real_shown' => true];
        }
        return ['primary' => $persona, 'secondary' => '', 'real_shown' => false];
    }

    public static function ResolveContact(string $mode, string $seatEmail, string $personalEmail, ?int $emailConsent): string
    {
        switch ($mode) {
            case 'seat':
                return $seatEmail;
            case 'personal':
                return $emailConsent === 1 ? $personalEmail : $seatEmail;
            default:
                return '';
        }
    }

    /** Numeric-entity encode every character so no literal "@" reaches the HTML. */
    public static function EncodeEmail(string $email): string
    {
        $out = '';
        $len = strlen($email);
        for ($i = 0; $i < $len; $i++) {
            $out .= '&#' . ord($email[$i]) . ';';
        }
        return $out;
    }
}
