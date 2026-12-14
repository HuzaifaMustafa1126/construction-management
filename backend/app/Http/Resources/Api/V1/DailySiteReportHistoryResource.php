<?php

namespace App\Http\Resources\Api\V1;

use App\Services\DailySiteReportHistoryService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DailySiteReportHistoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $event = $this->event;
        $label = DailySiteReportHistoryService::LABELS[$event];
        $details = match ($event) {
            'site_report.created' => ['new_status' => 'draft'],
            'site_report.submitted' => $this->submission(),
            'site_report.changes_requested', 'site_report.approved' => $this->review($event),
            'site_report.visibility_changed' => $this->visibility(),
            default => [],
        };

        return [
            'id' => $this->id,
            'event' => $event,
            'label' => $details['label'] ?? $label,
            'actor' => $this->causer ? ['id' => $this->causer->id, 'name' => $this->causer->name] : null,
            'created_at' => $this->created_at?->toISOString(),
        ] + $details;
    }

    private function submission(): array
    {
        $previous = $this->getExtraProperty('changes.before');

        return [
            'label' => $previous === 'changes_required' ? 'Resubmitted' : 'Submitted',
            'previous_status' => in_array($previous, ['draft', 'changes_required'], true) ? $previous : null,
            'new_status' => 'submitted',
        ];
    }

    private function review(string $event): array
    {
        $notes = $this->getExtraProperty('changes.review_notes');
        $visible = $this->getExtraProperty('changes.is_client_visible');

        return [
            'previous_status' => 'submitted',
            'new_status' => $event === 'site_report.approved' ? 'approved' : 'changes_required',
            'review_notes' => is_string($notes) ? $notes : null,
            'new_visibility' => is_bool($visible) ? $visible : null,
        ];
    }

    private function visibility(): array
    {
        $before = $this->visibilityValue('changes.before');
        $after = $this->visibilityValue('changes.after');

        return [
            'label' => match (true) {
                $before === false && $after === true => 'Published',
                $before === true && $after === false => 'Unpublished',
                default => 'Visibility updated',
            },
            'previous_visibility' => $before,
            'new_visibility' => $after,
        ];
    }

    private function visibilityValue(string $key): ?bool
    {
        // The visibility action can audit any representation accepted by Laravel's boolean rule.
        return match ($this->getExtraProperty($key)) {
            true, 1, '1' => true,
            false, 0, '0' => false,
            default => null,
        };
    }
}
