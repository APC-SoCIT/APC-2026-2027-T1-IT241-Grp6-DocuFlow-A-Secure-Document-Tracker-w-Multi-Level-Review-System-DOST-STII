<?php

namespace App\Services;

use App\Models\AiKnowledge;
use App\Models\AiSetting;
use App\Models\AuditLog;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * UC-03.6 Manage AI Knowledge and UC-03.7 AI Assistant settings. There is
 * no AI Assistant behind it yet: turning it on checks DOCUFLOW_AI_URL, and
 * while that is empty or doesn't answer, it stays off.
 */
class AiSettingsService
{
    public const UNREACHABLE = 'The AI Assistant cannot be reached. Please try again later.';

    public function __construct(private AuditService $audit) {}

    public function settings(): AiSetting
    {
        return AiSetting::firstOrCreate([], ['is_enabled' => false]);
    }

    /**
     * Approve a pending entry, with its text as edited (when it was). It
     * is used from the next submission or resubmission.
     */
    public function approve(User $actor, AiKnowledge $entry, ?string $text = null): void
    {
        DB::transaction(function () use ($actor, $entry, $text) {
            $entry = $this->locked($entry, [AiKnowledge::STATUS_PENDING]);
            $original = $entry->knowledge_text;
            $text = $text === null ? $original : trim($text);
            if ($text === '') {
                throw ValidationException::withMessages(['knowledge_text' => 'The entry text cannot be empty.']);
            }

            $entry->update([
                'knowledge_text' => $text,
                'status' => AiKnowledge::STATUS_ACTIVE,
                'decided_by_id' => $actor->id,
                'decided_at' => now(),
            ]);
            $edited = $text !== $original;
            $this->audit->record(AuditLog::AI_KNOWLEDGE_APPROVED, $actor,
                old: $edited ? ['knowledge_text' => $original, 'status' => AiKnowledge::STATUS_PENDING] : ['status' => AiKnowledge::STATUS_PENDING],
                new: $edited ? ['knowledge_text' => $text, 'status' => AiKnowledge::STATUS_ACTIVE] : ['status' => AiKnowledge::STATUS_ACTIVE],
                details: "Entry {$entry->id}");
        });
    }

    public function reject(User $actor, AiKnowledge $entry): void
    {
        DB::transaction(function () use ($actor, $entry) {
            $entry = $this->locked($entry, [AiKnowledge::STATUS_PENDING]);
            $entry->update(['status' => AiKnowledge::STATUS_REJECTED, 'decided_by_id' => $actor->id, 'decided_at' => now()]);
            $this->audit->record(AuditLog::AI_KNOWLEDGE_REJECTED, $actor,
                old: ['status' => AiKnowledge::STATUS_PENDING], new: ['status' => AiKnowledge::STATUS_REJECTED],
                details: "Entry {$entry->id}");
        });
    }

    /**
     * Edit an approved entry's text (Knowledge Base).
     */
    public function edit(User $actor, AiKnowledge $entry, string $text): void
    {
        DB::transaction(function () use ($actor, $entry, $text) {
            $entry = $this->locked($entry, [AiKnowledge::STATUS_ACTIVE, AiKnowledge::STATUS_DISABLED]);
            $text = trim($text);
            if ($text === '') {
                throw ValidationException::withMessages(['knowledge_text' => 'The entry text cannot be empty.']);
            }
            $old = $entry->knowledge_text;
            $entry->update(['knowledge_text' => $text]);
            $this->audit->record(AuditLog::AI_KNOWLEDGE_EDITED, $actor,
                old: ['knowledge_text' => $old], new: ['knowledge_text' => $text], details: "Entry {$entry->id}");
        });
    }

    /**
     * Disable or enable an approved entry.
     */
    public function setActive(User $actor, AiKnowledge $entry, bool $active): void
    {
        DB::transaction(function () use ($actor, $entry, $active) {
            $from = $active ? AiKnowledge::STATUS_DISABLED : AiKnowledge::STATUS_ACTIVE;
            $to = $active ? AiKnowledge::STATUS_ACTIVE : AiKnowledge::STATUS_DISABLED;
            $entry = $this->locked($entry, [$from]);
            $entry->update(['status' => $to]);
            $this->audit->record($active ? AuditLog::AI_KNOWLEDGE_ENABLED : AuditLog::AI_KNOWLEDGE_DISABLED, $actor,
                old: ['status' => $from], new: ['status' => $to], details: "Entry {$entry->id}");
        });
    }

    /**
     * Which document types get AI feedback ("Other" never does). While the
     * AI Assistant is on, at least one type must stay checked.
     *
     * @param  list<int>  $typeIds
     */
    public function saveTypes(User $actor, array $typeIds): void
    {
        DB::transaction(function () use ($actor, $typeIds) {
            $settings = $this->settings();
            $types = DocumentType::where('name', '!=', DocumentType::OTHER)->orderBy('id')->get();
            $chosen = $types->whereIn('id', $typeIds);
            if ($settings->is_enabled && $chosen->isEmpty()) {
                throw ValidationException::withMessages(['types' => 'While the AI Assistant is on, choose at least one document type.']);
            }

            $old = $types->where('ai_feedback_enabled', true)->pluck('name')->values()->all();
            foreach ($types as $type) {
                $type->update(['ai_feedback_enabled' => $chosen->contains('id', $type->id)]);
            }
            $new = $chosen->pluck('name')->values()->all();

            $settings->update(['last_changed_by_id' => $actor->id]);
            $settings->touch();
            $this->audit->record(AuditLog::AI_SETTINGS_CHANGED, $actor,
                old: ['document_types' => $old], new: ['document_types' => $new]);
        });
    }

    public function turnOff(User $actor): void
    {
        DB::transaction(function () use ($actor) {
            $settings = $this->settings();
            $settings->update(['is_enabled' => false, 'last_changed_by_id' => $actor->id]);
            $this->audit->record(AuditLog::AI_SETTINGS_CHANGED, $actor, old: ['is_enabled' => true], new: ['is_enabled' => false]);
        });
    }

    /**
     * Turn the AI Assistant on, if it answers within 3 seconds.
     *
     * @throws ValidationException When it can't be reached; it stays off.
     */
    public function turnOn(User $actor): void
    {
        if (! $this->reachable()) {
            throw ValidationException::withMessages(['ai' => self::UNREACHABLE]);
        }

        DB::transaction(function () use ($actor) {
            $settings = $this->settings();
            $settings->update(['is_enabled' => true, 'last_changed_by_id' => $actor->id]);
            $this->audit->record(AuditLog::AI_SETTINGS_CHANGED, $actor, old: ['is_enabled' => false], new: ['is_enabled' => true]);
        });
    }

    private function reachable(): bool
    {
        $url = config('docuflow.ai_url');
        if (blank($url)) {
            return false;
        }

        try {
            return Http::timeout(3)->connectTimeout(3)->get($url)->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The entry, locked, checked to be in one of the given statuses.
     *
     * @param  list<string>  $statuses
     */
    private function locked(AiKnowledge $entry, array $statuses): AiKnowledge
    {
        $locked = AiKnowledge::whereKey($entry->id)->lockForUpdate()->firstOrFail();
        if (! in_array($locked->status, $statuses, true)) {
            throw ValidationException::withMessages(['knowledge_text' => "This entry is {$locked->status}; it can no longer be changed this way."]);
        }

        return $locked;
    }
}
