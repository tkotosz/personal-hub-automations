<?php

declare(strict_types=1);

namespace App\Application\AnswerDecision\Component;

use App\Application\AnswerDecision\Data\Answer;
use App\Application\Shared\DecisionDesk;
use App\Domain\Decision;
use App\Domain\DecisionRefused;
use App\Domain\Scheduler;

/** Only the owner decides: whoever asks can't answer for them. A store can be down: that throws. */
final readonly class TakeAnswer
{
    public function __construct(private Scheduler $scheduler, private DecisionDesk $desk)
    {
    }

    public function __invoke(Answer $answer): Decision|DecisionRefused
    {
        if (!$answer->byOwner) {
            return new DecisionRefused('FORBIDDEN', 'Only the owner answers, in the admin app.');
        }

        return $this->scheduler->atomic(fn (): Decision|DecisionRefused => $this->desk->answer(
            $answer->id,
            $answer->choice,
            $answer->comment,
            $answer->buttonKey,
            $answer->fromButton,
        ));
    }
}
