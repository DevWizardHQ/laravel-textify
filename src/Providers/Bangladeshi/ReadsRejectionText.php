<?php

declare(strict_types=1);

namespace DevWizard\Textify\Providers\Bangladeshi;

use DevWizard\Textify\Routing\FailureReason;

trait ReadsRejectionText
{
    private function saysStatusUnknown(string $text): bool
    {
        return preg_match('/\bstatus\b.*\bunknown\b|\bunknown\b.*\bstatus\b/i', $text) === 1;
    }

    private function serverFailure(?string $code, string $text): ?FailureReason
    {
        return match (true) {
            $code === '408', $code === '504', preg_match('/time[ds]?[ -]?out/i', $text) === 1 => FailureReason::Timeout,
            preg_match('/^5\d\d$/', $code ?? '') === 1 => FailureReason::ServerError,
            default => null,
        };
    }

    private function saysBalanceShortage(string $text): bool
    {
        $short = '(?:insufficient|not enough|not sufficient|not have (?:enough|sufficient)|low|no)';
        $funds = '(?:balance|credits?(?!\s+card))';
        $unit = "(?:$funds|units?(?!\s+price))";
        $spent = '(?:exceeded|expired)';
        $is = '(?:[\s:]+(?:is|are|was|has|have|been))*[\s:]+';

        return preg_match("/\\b$short\\s+(?:(?:account|sms|your|the)\\s+)*$unit\\b/i", $text) === 1
            || preg_match("/\\b$unit$is(?:insufficient|not enough|not sufficient|low|expired)\\b/i", $text) === 1
            || preg_match("/\\b$funds{$is}exceeded\\b/i", $text) === 1
            || preg_match("/\\b$spent\\s+(?:your\\s+)?balance\\b/i", $text) === 1;
    }
}
