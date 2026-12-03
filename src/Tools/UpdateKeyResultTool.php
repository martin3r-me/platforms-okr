<?php

namespace Platform\Okr\Tools;

use Platform\Core\Contracts\ToolContract;
use Platform\Core\Contracts\ToolContext;
use Platform\Core\Contracts\ToolMetadataContract;
use Platform\Core\Contracts\ToolResult;
use Platform\Okr\Models\KeyResult;
use Platform\Okr\Models\KeyResultPerformance;
use Platform\Okr\Tools\Concerns\ResolvesOkrScope;

class UpdateKeyResultTool implements ToolContract, ToolMetadataContract
{
    use ResolvesOkrScope;

    public function getName(): string
    {
        return 'okr.key_results.PUT';
    }

    public function getDescription(): string
    {
        return 'PUT /okr/key-results/{id} - Aktualisiert ein Erfolgskriterium. Optional cycle_id zur Kontext-Validierung.';
    }

    public function getSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'integer', 'description' => 'KeyResult-ID (required).'],
                'cycle_id' => ['type' => 'integer', 'description' => 'Optional: Kontext-Validierung (KR muss zu diesem Cycle gehören).'],
                'objective_id' => ['type' => 'integer', 'description' => 'Optional: Validierungskontext (wird nicht geändert).'],
                'title' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'order' => ['type' => 'integer'],
                'manager_user_id' => ['type' => 'integer'],
                // Rollup-Steuerung (Objective-Aggregation)
                'weight' => [
                    'type' => 'number',
                    'description' => 'Optional: Gewicht des KR im Objective-Score. Default 1. Beispiel: KR-1=2, KR-2=1 → KR-1 zählt doppelt.',
                ],
                'role' => [
                    'type' => 'string',
                    'enum' => ['score', 'gate', 'info'],
                    'description' => 'Optional: Rolle im Objective-Rollup. score=gewichteter Beitrag (Default); gate=muss erreicht sein, blockt Objective-Completion, verdünnt den Score aber nicht; info=nur Anzeige, zählt nicht.',
                ],
                // Optional: neue Performance-Version schreiben (wie UI)
                'value_type' => [
                    'type' => 'string',
                    'enum' => ['boolean', 'absolute', 'relative'],
                    'description' => 'Optional: Wenn gesetzt (oder target/current/is_completed), wird eine neue Performance-Version erzeugt. relative wird intern als percentage gespeichert.',
                ],
                'target_value' => [
                    'type' => 'number',
                    'description' => 'Optional: Zielwert (required, wenn value_type != boolean und du eine Performance-Version erzeugen willst).',
                ],
                'current_value' => [
                    'description' => 'Optional: Aktueller Wert. Bei boolean true/false; sonst Zahl.',
                    'oneOf' => [
                        ['type' => 'number'],
                        ['type' => 'boolean'],
                    ],
                ],
                'is_completed' => [
                    'type' => 'boolean',
                    'description' => 'Optional: Nur relevant für boolean.',
                ],
            ],
            'required' => ['id'],
        ];
    }

    public function execute(array $arguments, ToolContext $context): ToolResult
    {
        try {
            if (!$context->user) {
                return ToolResult::error('AUTH_ERROR', 'Kein User im Kontext gefunden.');
            }

            $id = $this->normalizeId($arguments['id'] ?? null);
            if (!$id) {
                return ToolResult::error('VALIDATION_ERROR', 'id ist erforderlich.');
            }

            $teamId = $this->resolveOkrTeamId($context);
            if (!$teamId) {
                return ToolResult::error('MISSING_TEAM', 'Kein Team im Kontext gefunden (OKR ist root-scoped).');
            }

            $kr = KeyResult::query()
                ->where('team_id', $teamId)
                ->with('objective')
                ->find($id);
            if (!$kr) {
                return ToolResult::error('NOT_FOUND', "Erfolgskriterium {$id} nicht gefunden (Team-ID: {$teamId}).");
            }

            $cycleId = $this->normalizeId($arguments['cycle_id'] ?? null);
            if ($cycleId && (int)($kr->objective?->cycle_id) !== (int)$cycleId) {
                return ToolResult::error('CONTEXT_MISMATCH', "Erfolgskriterium {$id} gehört nicht zu cycle_id {$cycleId}.");
            }

            $objectiveId = $this->normalizeId($arguments['objective_id'] ?? null);
            if ($objectiveId && (int)$kr->objective_id !== (int)$objectiveId) {
                return ToolResult::error('CONTEXT_MISMATCH', "Erfolgskriterium {$id} gehört nicht zu objective_id {$objectiveId}.");
            }

            if (array_key_exists('role', $arguments)
                && ! in_array($arguments['role'], ['score', 'gate', 'info'], true)) {
                return ToolResult::error('VALIDATION_ERROR', 'role muss score|gate|info sein.');
            }
            if (array_key_exists('weight', $arguments) && (! is_numeric($arguments['weight']) || $arguments['weight'] < 0)) {
                return ToolResult::error('VALIDATION_ERROR', 'weight muss eine Zahl ≥ 0 sein.');
            }

            // Eine Wahrheit pro KR: metrik-getriebene KRs akzeptieren keine manuellen Werte.
            $hasPerfInput = array_key_exists('value_type', $arguments)
                || array_key_exists('target_value', $arguments)
                || array_key_exists('current_value', $arguments)
                || array_key_exists('is_completed', $arguments);
            if ($hasPerfInput && $kr->isMetricDriven()) {
                return ToolResult::error('MEASURE_DRIVEN', "Erfolgskriterium {$id} wird von Measures gesteuert — manuelle Werte (value_type/target_value/current_value/is_completed) sind gesperrt, sonst überschreibt der nächste Sync sie. Passe die Measures an (okr.kr_measures.*) oder entferne sie, um das KR manuell zu führen.");
            }

            $dirty = false;
            foreach (['title', 'description', 'order', 'manager_user_id', 'weight', 'role'] as $field) {
                if (array_key_exists($field, $arguments)) {
                    $kr->{$field} = $arguments[$field];
                    $dirty = true;
                }
            }
            if ($dirty) {
                $kr->save();
            }

            // Optional: neue Performance-Version erzeugen (nur manuelle KRs, s. Guard oben)
            if ($hasPerfInput) {
                $valueType = array_key_exists('value_type', $arguments)
                    ? ($arguments['value_type'] ?? null)
                    : ($kr->performance?->type ? $this->normalizeKeyResultValueType($kr->performance->type) : null);

                $perfType = $this->mapValueTypeToPerformanceType(is_string($valueType) ? $valueType : null);
                if (!$perfType) {
                    return ToolResult::error('VALIDATION_ERROR', "value_type muss einer der Werte sein: boolean|absolute|relative.");
                }

                $target = $arguments['target_value'] ?? ($kr->performance?->target_value ?? null);
                if ($perfType !== 'boolean' && !is_numeric($target)) {
                    return ToolResult::error('VALIDATION_ERROR', "target_value ist erforderlich (number), wenn value_type != boolean und eine Performance gesetzt wird.");
                }

                $currentArg = array_key_exists('current_value', $arguments)
                    ? $arguments['current_value']
                    : ($kr->performance?->current_value ?? 0);

                $isCompleted = (bool)($arguments['is_completed'] ?? ($kr->performance?->is_completed ?? false));

                $current = null;
                if ($perfType === 'boolean') {
                    // boolean: target=1, current=1/0, is_completed spiegelt current
                    $completed = array_key_exists('is_completed', $arguments)
                        ? (bool)$arguments['is_completed']
                        : (bool)$currentArg;
                    $isCompleted = $completed;
                    $target = 1.0;
                    $current = $completed ? 1.0 : 0.0;
                } else {
                    $current = is_numeric($currentArg) ? (float)$currentArg : 0.0;
                }

                $targetValue = (float) $target;
                $performanceScore = $perfType === 'boolean'
                    ? ($isCompleted ? 1.0 : 0.0)
                    : ($targetValue > 0 ? min(1.0, max(0.0, $current / $targetValue)) : 0.0);

                $kr->performances()->create([
                    'type' => $perfType,
                    'target_value' => $perfType === 'boolean' ? 1.0 : $targetValue,
                    'current_value' => $current,
                    'is_completed' => $perfType === 'boolean' ? $isCompleted : (bool)($kr->performance?->is_completed ?? false),
                    'performance_score' => $performanceScore,
                    'team_id' => $kr->team_id,
                    'user_id' => $context->user->id,
                ]);
            }

            // Objective sofort hochrollen (Gewicht/Rolle/Performance beeinflussen den Score)
            $objectiveProgress = null;
            $objective = \Platform\Okr\Models\Objective::with([
                'cycle.okr',
                'keyResults' => fn ($q) => $q->withCount('measures'),
                'keyResults.performances',
            ])->find($kr->objective_id);
            if ($objective) {
                $agg = resolve(\Platform\Okr\Services\OkrRollupService::class)->evaluateObjective($objective);
                $objectiveProgress = $agg['progress'];
            }

            return ToolResult::success([
                'id' => $kr->id,
                'uuid' => $kr->uuid,
                'objective_id' => $kr->objective_id,
                'title' => $kr->title,
                'order' => $kr->order,
                'weight' => (float) $kr->weight,
                'role' => $kr->role,
                'objective_progress' => $objectiveProgress,
                'message' => 'Erfolgskriterium aktualisiert und Objective neu bewertet.',
            ]);
        } catch (\Throwable $e) {
            return ToolResult::error('EXECUTION_ERROR', 'Fehler beim Aktualisieren des Erfolgskriteriums: ' . $e->getMessage());
        }
    }

    public function getMetadata(): array
    {
        return [
            'category' => 'mutate',
            'tags' => ['okr', 'key_results', 'update'],
            'read_only' => false,
            'requires_auth' => true,
            'requires_team' => false,
            'risk_level' => 'medium',
            'idempotent' => false,
            'dry_run' => 'transactional',
        ];
    }
}


