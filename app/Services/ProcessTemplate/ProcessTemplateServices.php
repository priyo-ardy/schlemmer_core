<?php

namespace App\Services\ProcessTemplate;

use App\Jobs\ProcessFunctionQueueJob;
use App\Repositories\ProcessTemplate\ProcessTemplateRepository;
use App\Services\ChangeLogs\ChangeLogsService;
use App\Services\ProcessRevision\ProcessRevisionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Str;

class ProcessTemplateServices
{
    public function __construct(
        protected ProcessTemplateRepository $processRepo,
        protected ProcessRevisionService $revisionService,
        protected ChangeLogsService $logService
    ) {}

    private function parseProcessId(string $processId): array
    {
        [$parentRaw, $childRaw] = array_pad(explode('.', trim($processId), 2), 2, null);

        $parent = (int) $parentRaw;
        $child = ($childRaw !== null && $childRaw !== '') ? (int) $childRaw : null;

        return [$parent, $child];
    }

    private function mapDetailItem(array $item, int $index, ?int $userId, ?int $headerId = null): array
    {
        $severity = (int) ($item['severity'] ?? 0);
        $occurrence = (int) ($item['occurrence'] ?? 0);
        $detection = (int) ($item['detection'] ?? 0);
        $rpn = ($severity > 0 && $occurrence > 0 && $detection > 0)
            ? ($severity * $occurrence * $detection)
            : 0;

        $resultSeverity = (int) ($item['result_severity'] ?? 0);
        $resultOccurrence = (int) ($item['result_occurrence'] ?? 0);
        $resultDetection = (int) ($item['result_detection'] ?? 0);
        $resultRpn = ($resultSeverity > 0 && $resultOccurrence > 0 && $resultDetection > 0)
            ? ($resultSeverity * $resultOccurrence * $resultDetection)
            : 0;

        $row = [
            'order' => $index + 1,
            'uuid' => $item['uuid'] ?? (string) Str::uuid7(),
            'previous_problem' => strtoupper(trim($item['previous_problem'] ?? '')),
            'requirements' => trim($item['requirements'] ?? ''),
            'potential_failure_mode' => trim($item['potential_failure_mode'] ?? ''),
            'potential_effect_of_failure' => trim($item['potential_effect_of_failure'] ?? ''),
            'potential_cause_of_failure' => trim($item['potential_cause_of_failure'] ?? ''),
            'classification' => !empty($item['classification']) ? trim($item['classification']) : '',
            'occurrence' => $occurrence,
            'detection' => $detection,
            'rpn' => $rpn,
            'recommended_action' => !empty($item['recommended_action']) ? trim($item['recommended_action']) : 'None',
            'severity' => $severity,
            'controls_prevention' => trim($item['controls_prevention'] ?? ''),
            'controls_detection' => trim($item['controls_detection'] ?? ''),
            'responsibility' => $item['responsibility'] ?? null,
            'target_completion_date' => $item['target_completion_date'] ?? null,
            'action_taken_completion_date' => $item['action_taken_completion_date'] ?? null,
            'result_severity' => $resultSeverity,
            'result_occurrence' => $resultOccurrence,
            'result_detection' => $resultDetection,
            'result_rpn' => $resultRpn,
            'updated_by' => $userId,
            'updated_at' => now(),
        ];

        if ($headerId !== null) {
            $row['id'] = $item['id'] ?? null;
            $row['header_id'] = $headerId;
        }

        return $row;
    }

    public function storedData(array $data)
    {
        $userId = Auth::id();

        try {
            return DB::transaction(function () use ($data, $userId) {
                [$processParent, $processChild] = $this->parseProcessId((string) $data['process_id']);

                if ($this->processRepo->existsByParentAndChild($processParent, $processChild)) {
                    throw new \RuntimeException('Process ID already registered.');
                }

                $headerData = [
                    'name' => trim($data['name']),
                    'process_parent' => $processParent,
                    'process_child' => $processChild,
                    'sequence' => $this->processRepo->getLasSequence() + 1,
                    'revision' => 0,
                    'remark' => !empty($data['remark']) ? trim($data['remark']) : 'Initial PFMEA',
                    'is_active' => true,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ];

                $processFunction = $this->processRepo->storeHeader($headerData);

                $detailsData = collect($data['processItems'] ?? [])
                    ->map(fn($item, $index) => $this->mapDetailItem($item, $index, $userId))
                    ->values()
                    ->all();

                $processDetails = $this->processRepo->storeDetails($processFunction, $detailsData);

                $this->revisionService->createSnapShot(
                    header: $processFunction,
                    action: 'CREATE',
                    reason: 'Initial PFMEA'
                );

                $dataLogs = [
                    'header' => $processFunction->toArray(),
                    'details' => $processDetails->toArray(),
                ];

                $this->logService->store($processFunction, 'create', 'Initialize new process function data', null, $dataLogs);
                activity('save_process_function_header')
                    ->causedBy($userId)
                    ->performedOn($processFunction)
                    ->withProperties([
                        'header_data' => $processFunction->toArray(),
                        'detail_data' => $processDetails->toArray(),
                        'ip' => Request::ip(),
                    ])
                    ->log('Save success: Successfully saved new process function header data');

                return $processFunction;
            });
        } catch (\Throwable $e) {
            Log::error('Failed to save Process Function: ' . $e->getMessage());
            activity('system_error')
                ->causedBy($userId)
                ->withProperties([
                    'error_message' => $e->getMessage(),
                    'input_data' => $data,
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ])
                ->log('Save failed: ' . $e->getMessage());

            throw $e;
        }
    }

    public function updateData(int $id, array $data)
    {
        $userId = Auth::id();

        try {
            return DB::transaction(function () use ($id, $data, $userId) {
                [$processParent, $processChild] = $this->parseProcessId((string) $data['process_id']);

                $oldHeaderData = $this->processRepo->getHeaderById($id);
                $oldDetailData = $this->processRepo->getDetailData($id);
                $nextRevision = ($oldHeaderData->revision ?? 0) + 1;

                if ($this->processRepo->existsByParentAndChild($processParent, $processChild, $id)) {
                    throw new \RuntimeException('Process parent and child combination already exists.');
                }

                $headerData = [
                    'process_parent' => $processParent,
                    'process_child' => $processChild,
                    'name' => trim($data['name']),
                    'revision' => $nextRevision,
                    'remark' => trim($data['remark'] ?? ''),
                    'updated_by' => $userId,
                ];

                $freshHeader = $this->processRepo->updateHeader($id, $headerData);

                $incomingDetails = collect($data['processItems'] ?? []);
                $incomingIds = $incomingDetails->pluck('id')->filter()->values()->all();
                $this->processRepo->deleteDetailsNotIn($id, $incomingIds);

                $detailsToSave = $incomingDetails
                    ->map(fn($item, $index) => $this->mapDetailItem($item, $index, $userId, $id))
                    ->values()
                    ->all();

                if (!empty($detailsToSave)) {
                    $this->processRepo->upsertDetails($detailsToSave);
                }

                $freshDetail = $this->processRepo->getDetailData($id);

                $this->revisionService->createSnapShot(
                    header: $freshHeader,
                    action: 'UPDATE',
                    reason: !empty($data['reason']) ? trim($data['reason']) : null
                );

                $oldData = [
                    'header' => $oldHeaderData->toArray(),
                    'detail' => $oldDetailData->toArray(),
                ];

                $newData = [
                    'header' => $freshHeader->toArray(),
                    'detail' => $freshDetail->toArray(),
                ];

                $this->logService->store($freshHeader, 'update', $data['reason'] ?? '', $oldData, $newData);

                ProcessFunctionQueueJob::dispatch('update', [
                    'id' => $freshHeader->id,
                    'reason' => $data['reason'] ?? '',
                    'old_details' => $oldDetailData->toArray(),
                    'new_detail' => $freshDetail->toArray(),
                ], $userId)->afterCommit();

                return $freshHeader;
            });
        } catch (\Throwable $e) {
            Log::error('Failed to update Process Function: ' . $e->getMessage());
            activity('system_error')
                ->causedBy($userId)
                ->withProperties([
                    'error_message' => $e->getMessage(),
                    'input_data' => $data,
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString(),
                    'ip' => Request::ip(),
                ])
                ->log('Update failed: ' . $e->getMessage());

            throw $e;
        }
    }

    public function getLogs(int $headerId)
    {
        try {
            return $this->processRepo->getLogs($headerId);
        } catch (\Throwable $e) {
            Log::error('Failed to load process function logs: ' . $e->getMessage());
            activity('get_process_logs')
                ->causedBy(Auth::id())
                ->withProperties([
                    'header_id' => $headerId,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'ip' => Request::ip(),
                ])
                ->log('Load failed: Failed to load process function logs');

            throw $e;
        }
    }

    public function getLogDetail(int $logId)
    {
        try {
            return $this->processRepo->getLogDetail($logId);
        } catch (\Throwable $e) {
            Log::error('Failed to load process function log detail: ' . $e->getMessage());
            activity('get_process_log_detail')
                ->causedBy(Auth::id())
                ->withProperties([
                    'log_id' => $logId,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'ip' => Request::ip(),
                ])
                ->log('Load failed: Failed to load process function log detail');

            throw $e;
        }
    }

    public function deleteAll(array $data): bool
    {
        $userId = Auth::id();
        $ids = $data['ids'] ?? [];

        try {
            return DB::transaction(function () use ($data, $ids, $userId) {
                if (empty($ids)) {
                    throw new \InvalidArgumentException('Mass delete failed, no process function ids provided.');
                }

                $processes = $this->processRepo->findManyByIds($ids);

                if ($processes->isEmpty()) {
                    throw new \RuntimeException('No data found from provided process function ids, delete failed.');
                }

                foreach ($processes as $prc) {
                    $this->logService->store($prc, 'delete', trim($data['remark'] ?? ''), $prc->toArray(), null);
                    activity('delete_process_function')
                        ->causedBy($userId)
                        ->performedOn($prc)
                        ->withProperties([
                            'input_id' => $prc->id,
                            'ip' => Request::ip(),
                        ])
                        ->log('Delete success: Successfully deleted process function data');
                }

                $this->processRepo->deleteAll($ids);

                ProcessFunctionQueueJob::dispatch('delete', [
                    'ids' => $ids,
                    'remark' => $data['remark'] ?? '',
                ], $userId)->afterCommit();

                return true;
            });
        } catch (\Throwable $e) {
            activity('mass_delete_process_function')
                ->causedBy($userId)
                ->withProperties([
                    'input_id' => $ids,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString(),
                    'ip' => Request::ip(),
                ])
                ->log('Delete failed: failed to perform mass delete action');

            throw $e;
        }
    }

    public function getLogsData(int $id)
    {
        try {
            return $this->logService->getLogsData($id, 'process_functions');
        } catch (\Throwable $e) {
            activity('get_logs_data')
                ->causedBy(Auth::id())
                ->withProperties([
                    'input_id' => $id,
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString(),
                    'ip' => Request::ip(),
                ])
                ->log('Load failed: Failed to load process history data');

            throw $e;
        }
    }

    public function searchProcess(?string $search)
    {
        return $this->processRepo->searchProcess($search);
    }
}
