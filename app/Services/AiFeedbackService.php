<?php

namespace App\Services;

use App\Models\AiFeedback;
use App\Models\AiSetting;
use App\Models\Attachment;
use App\Models\Document;
use App\Models\DocumentVersion;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;

/**
 * The AI feedback of a submission: one row per review level it goes
 * through. Nothing generates feedback yet, so each row only says why there
 * is none.
 */
class AiFeedbackService
{
    /**
     * Record the version's AI feedback, from the document's first review
     * level up to Level 3. "Other" documents never get any. A failure is
     * logged and undone on its own, so the submission still goes through.
     *
     * @return bool False when the rows could not be saved.
     */
    public function recordFor(DocumentVersion $version): bool
    {
        try {
            DB::transaction(function () use ($version) {
                $document = $version->document;
                $status = $this->statusFor($document, $version);
                if ($status === null) {
                    return;
                }

                foreach (range($document->first_review_level, 3) as $level) {
                    $version->aiFeedback()->firstOrCreate(['review_level' => $level], ['status' => $status]);
                }
            });

            return true;
        } catch (DeadlockException $e) {
            // The database undid the whole submission, not only these rows.
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Why there is no AI feedback, or null when the document never gets any.
     */
    private function statusFor(Document $document, DocumentVersion $version): ?string
    {
        $type = $document->documentType;

        return match (true) {
            $type->isOther() => null,
            ! AiSetting::value('is_enabled') => AiFeedback::STATUS_AI_OFF,
            ! $type->ai_feedback_enabled => AiFeedback::STATUS_TYPE_NOT_SELECTED,
            $version->attachments()->where('check_result', Attachment::CHECK_CHECKED)->doesntExist() => AiFeedback::STATUS_NO_READABLE_FILE,
            default => AiFeedback::STATUS_AI_UNAVAILABLE,
        };
    }
}
