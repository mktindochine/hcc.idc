<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceImporter
{
    /** Lưu danh sách dòng xem trước vào file (tránh vượt max_allowed_packet), trả về chuỗi JSON nhỏ để lưu DB. */
    public static function storePreview(array $rows): string
    {
        $dir = storage_path('app/attendance_previews');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $name = bin2hex(random_bytes(16)).'.json';
        file_put_contents($dir.'/'.$name, json_encode($rows, JSON_UNESCAPED_UNICODE));

        return json_encode(['file' => $name]);
    }

    public static function loadPreview(?string $raw): array
    {
        $data = $raw ? json_decode($raw, true) : null;
        if (is_array($data) && isset($data['file']) && is_string($data['file']) && preg_match('/^[a-f0-9]{32}\.json$/', $data['file'])) {
            $path = storage_path('app/attendance_previews/'.$data['file']);

            return is_file($path) ? (json_decode(file_get_contents($path), true) ?: []) : [];
        }

        return is_array($data) ? $data : [];
    }

    public static function deletePreviewFile(?string $raw): void
    {
        $data = $raw ? json_decode($raw, true) : null;
        if (is_array($data) && isset($data['file']) && is_string($data['file']) && preg_match('/^[a-f0-9]{32}\.json$/', $data['file'])) {
            @unlink(storage_path('app/attendance_previews/'.$data['file']));
        }
    }

    public function inspect(array $rows): array
    {
        $codes = [];
        $dates = [];
        foreach ($rows as $r) {
            if (!empty($r['code'])) {
                $codes[(string) $r['code']] = true;
            }
            if (!empty($r['date'])) {
                $dates[(string) $r['date']] = true;
            }
        }

        $codes = array_keys($codes);
        $dates = array_keys($dates);

        $employees = [];
        foreach (array_chunk($codes, 1000) as $chunk) {
            $records = DB::table('employees')->whereIn('employee_code', $chunk)->get();
            foreach ($records as $emp) {
                $employees[(string) $emp->employee_code] = $emp;
            }
        }

        $employeeIds = array_map(fn($e) => $e->id, $employees);

        $oldEntries = [];
        $dailyAdjustments = [];
        if (!empty($employeeIds) && !empty($dates)) {
            $minDate = min($dates);
            $maxDate = max($dates);
            foreach (array_chunk($employeeIds, 1000) as $chunk) {
                $entries = DB::table('attendance_entries')
                    ->whereIn('employee_id', $chunk)
                    ->whereBetween('work_date', [$minDate, $maxDate])
                    ->get();
                foreach ($entries as $e) {
                    $oldEntries[$e->employee_id . '_' . $e->work_date] = $e;
                }

                $adjustments = DB::table('daily_attendances')
                    ->whereIn('employee_id', $chunk)
                    ->whereBetween('work_date', [$minDate, $maxDate])
                    ->where('has_request', true)
                    ->get();
                foreach ($adjustments as $d) {
                    $dailyAdjustments[$d->employee_id . '_' . $d->work_date] = $d;
                }
            }
        }

        $lockedPeriods = DB::table('attendance_periods')->where('status', 'locked')->get();
        $lockedDateCache = [];

        foreach ($rows as &$r) {
            $r['old'] = null;
            $r['new_employee'] = false;
            $r['duplicate'] = false;
            if (!empty($r['errors'])) {
                continue;
            }
            $codeStr = (string) $r['code'];
            $employee = $employees[$codeStr] ?? null;
            $r['new_employee'] = ! $employee;
            if ($employee) {
                if ($employee->name !== $r['name']) {
                    $r['errors'][] = "Tên trong file ({$r['name']}) không khớp hồ sơ ({$employee->name}).";
                }
                if ($employee->status !== 'active') {
                    $r['warnings'][] = 'Nhân viên đã ngừng hoạt động (vẫn nhập)';
                }
                $key = $employee->id . '_' . $r['date'];
                $old = $oldEntries[$key] ?? null;
                $r['old'] = $old ? [
                    'id' => $old->id,
                    'employee_id' => $old->employee_id,
                    'employee_name' => $old->employee_name,
                    'department_id' => $old->department_id ?? null,
                    'work_date' => $old->work_date,
                    'checkin' => $old->checkin,
                    'checkout' => $old->checkout,
                ] : null;
                $r['duplicate'] = $old && $old->checkin === $r['in'] && $old->checkout === $r['out'] && $old->employee_name === $r['name'] && (isset($old->department_id) ? $old->department_id === $employee->department_id : true);
                if (isset($dailyAdjustments[$key])) {
                    $r['errors'][] = 'Ngày đã có phiếu điều chỉnh; cần đối soát riêng.';
                }
            }
            if ($r['date']) {
                if (!array_key_exists($r['date'], $lockedDateCache)) {
                    $dYear = (int) substr($r['date'], 0, 4);
                    $dMonth = (int) substr($r['date'], 5, 2);
                    $lockedDateCache[$r['date']] = $lockedPeriods->contains(function ($p) use ($r, $dYear, $dMonth) {
                        return ($p->start_date && $p->end_date && $p->start_date <= $r['date'] && $p->end_date >= $r['date'])
                            || ($p->year == $dYear && $p->month == $dMonth);
                    });
                }
                if ($lockedDateCache[$r['date']]) {
                    $r['errors'][] = 'Kỳ công đã khóa.';
                }
            }
        }

        return $rows;
    }

    private function locked(string $date): bool
    {
        return DB::table('attendance_periods')->where('status', 'locked')->where(function ($q) use ($date) {
            $q->where(function ($q) use ($date) {
            $q->where('start_date', '<=', $date)->where('end_date', '>=', $date);
            })
              ->orWhere(function ($q) use ($date) {
              $q->where('year', (int) substr($date, 0, 4))->where('month', (int) substr($date, 5, 2));
              });
        })->exists();
    }

    public function commit(int $id, int $user, bool $create, bool $replace): array
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(300);

        return DB::transaction(function () use ($id, $user, $create, $replace) {
            $batch = DB::table('attendance_imports')->where('id', $id)->where('uploaded_by', $user)->lockForUpdate()->first();
            if (! $batch || $batch->status !== 'pending' || ! $batch->preview || now()->gt($batch->expires_at)) {
                throw ValidationException::withMessages(['file' => 'Bản xem trước đã hết hạn hoặc đã nhập. Hãy tải file lại.']);
            }
            $rows = self::loadPreview($batch->preview);
            $success = 0;
            $duplicate = 0;
            $skipped = 0;
            $errors = 0;
            $created = [];

            // 1. Ensure and lock periods for all unique months in the import once
            $months = [];
            foreach ($rows as $r) {
                if (!empty($r['date']) && empty($r['errors'])) {
                    $months[substr($r['date'], 0, 7)] = $r['date'];
                }
            }
            foreach ($months as $ym => $date) {
                $period = \Carbon\Carbon::parse($date);
                DB::table('attendance_periods')->insertOrIgnore([
                    'year' => $period->year,
                    'month' => $period->month,
                    'start_date' => $period->copy()->startOfMonth()->toDateString(),
                    'end_date' => $period->copy()->endOfMonth()->toDateString(),
                    'status' => 'open',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('attendance_periods')
                    ->where('year', $period->year)
                    ->where('month', $period->month)
                    ->lockForUpdate()
                    ->get();
            }

            // 2. Lock and retrieve employees
            $validCodes = array_values(array_unique(array_filter(array_column($rows, 'code'))));
            $employees = [];
            foreach (array_chunk($validCodes, 1000) as $chunk) {
                $records = DB::table('employees')->whereIn('employee_code', $chunk)->lockForUpdate()->get();
                foreach ($records as $emp) {
                    $employees[(string) $emp->employee_code] = $emp;
                }
            }

            $now = now();

            // Đảm bảo các dòng có cảnh báo "ngừng hoạt động" không bị coi là lỗi kể cả từ preview cũ
            foreach ($rows as &$item) {
                if (!empty($item['errors'])) {
                    $item['errors'] = array_values(array_filter($item['errors'], fn($err) => !str_contains($err, 'ngừng hoạt động')));
                }
            }
            unset($item);

            // 3. Đối chiếu lại toàn bộ dòng ứng viên trong 1 lần batch (tránh N+1 query cho từng dòng)
            $candidateIndices = [];
            $candidates = [];
            foreach ($rows as $idx => $r) {
                if (!empty($r['errors'])) {
                    continue;
                }
                if (($r['new_employee'] && ! $create) || ($r['old'] && ! $r['duplicate'] && ! $replace)) {
                    continue;
                }
                $candidateIndices[] = $idx;
                $clean = $r;
                $clean['errors'] = [];
                $clean['warnings'] = [];
                $candidates[] = $clean;
            }

            $inspectedCandidates = !empty($candidates) ? $this->inspect($candidates) : [];
            $currentMap = [];
            foreach ($candidateIndices as $pos => $origIdx) {
                $currentMap[$origIdx] = $inspectedCandidates[$pos];
            }

            $normalizeOld = static function (?array $old): ?array {
                if (! $old) {
                    return null;
                }

                return [
                    'id' => $old['id'] ?? null,
                    'employee_id' => $old['employee_id'] ?? null,
                    'employee_name' => $old['employee_name'] ?? null,
                    'department_id' => $old['department_id'] ?? null,
                    'work_date' => $old['work_date'] ?? null,
                    'checkin' => $old['checkin'] ?? null,
                    'checkout' => $old['checkout'] ?? null,
                ];
            };

            $writableRows = [];
            $newEmployeesPayload = [];

            foreach ($rows as $idx => $r) {
                if (!empty($r['errors'])) {
                    $errors++;
                    continue;
                }
                if (($r['new_employee'] && ! $create) || ($r['old'] && ! $r['duplicate'] && ! $replace)) {
                    $skipped++;
                    continue;
                }

                $codeStr = (string) $r['code'];
                $current = $currentMap[$idx];
                if ($current['errors'] || $normalizeOld($current['old']) != $normalizeOld($r['old']) || $current['new_employee'] !== $r['new_employee']) {
                    throw ValidationException::withMessages(['file' => 'Dữ liệu đã thay đổi từ lúc xem trước (dòng '.$r['line'].'). Chưa nhập dòng nào. Hãy tải file lại.']);
                }
                if ($current['duplicate']) {
                    $duplicate++;
                    continue;
                }

                if (! isset($employees[$codeStr]) && ! isset($newEmployeesPayload[$codeStr])) {
                    $newEmployeesPayload[$codeStr] = [
                        'employee_code' => $r['code'],
                        'name' => $r['name'],
                        'department_id' => null,
                        'manager_id' => null,
                        'status' => 'active',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                $writableRows[] = $r;
            }

            // 4. Tạo hàng loạt nhân viên mới (nếu có)
            if (!empty($newEmployeesPayload)) {
                foreach (array_chunk(array_values($newEmployeesPayload), 500) as $chunk) {
                    DB::table('employees')->insert($chunk);
                }
                foreach (array_chunk(array_map('strval', array_keys($newEmployeesPayload)), 1000) as $codeChunk) {
                    $insertedEmps = DB::table('employees')->whereIn('employee_code', $codeChunk)->get();
                    foreach ($insertedEmps as $emp) {
                        $employees[(string) $emp->employee_code] = $emp;
                    }
                }
            }

            // 5. Chuẩn bị dữ liệu insert / update theo lô cho attendance_entries
            $toInsert = [];
            $toUpdate = [];
            foreach ($writableRows as $r) {
                $emp = $employees[(string) $r['code']];
                $payload = [
                    'employee_id' => $emp->id,
                    'work_date' => $r['date'],
                    'employee_name' => $r['name'],
                    'department_id' => $emp->department_id,
                    'checkin' => $r['in'],
                    'checkout' => $r['out'],
                    'attendance_import_id' => $id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if ($r['old']) {
                    $toUpdate[] = $payload;
                } else {
                    $toInsert[] = $payload;
                }
            }

            foreach (array_chunk($toInsert, 500) as $chunk) {
                DB::table('attendance_entries')->insert($chunk);
            }

            foreach (array_chunk($toUpdate, 500) as $chunk) {
                DB::table('attendance_entries')->upsert(
                    $chunk,
                    ['employee_id', 'work_date'],
                    ['employee_name', 'department_id', 'checkin', 'checkout', 'attendance_import_id', 'updated_at']
                );
            }

            // Lấy ID các bản ghi vừa insert để ghi audit_logs chính xác
            $insertedEntryIds = [];
            if (!empty($toInsert)) {
                $createdEntries = DB::table('attendance_entries')
                    ->where('attendance_import_id', $id)
                    ->select('id', 'employee_id', 'work_date')
                    ->get();
                foreach ($createdEntries as $ce) {
                    $insertedEntryIds[$ce->employee_id.'_'.$ce->work_date] = $ce->id;
                }
            }

            $auditLogs = [];
            foreach ($writableRows as $r) {
                $emp = $employees[(string) $r['code']];
                $entryId = $r['old'] ? $r['old']['id'] : ($insertedEntryIds[$emp->id.'_'.$r['date']] ?? null);
                $values = [
                    'employee_name' => $r['name'],
                    'department_id' => $emp->department_id,
                    'checkin' => $r['in'],
                    'checkout' => $r['out'],
                    'attendance_import_id' => $id,
                    'updated_at' => $now,
                ];
                $auditLogs[] = [
                    'user_id' => $user,
                    'action' => $r['old'] ? 'attendance_import_update' : 'attendance_import_create',
                    'model_type' => 'attendance_entries',
                    'model_id' => $entryId,
                    'old_values' => $r['old'] ? json_encode($r['old']) : null,
                    'new_values' => json_encode($values + ['employee_id' => $emp->id, 'work_date' => $r['date']]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $success++;
            }

            foreach (array_chunk($auditLogs, 500) as $chunk) {
                DB::table('audit_logs')->insert($chunk);
            }

            self::deletePreviewFile($batch->preview);
            DB::table('attendance_imports')->where('id', $id)->update([
                'status' => 'completed',
                'success_rows' => $success,
                'duplicate_rows' => $duplicate,
                'error_rows' => $errors,
                'processed_rows' => count($rows),
                'error_message' => $skipped.' dòng bỏ qua theo lựa chọn.',
                'preview' => null,
                'started_at' => now(),
                'completed_at' => now(),
                'updated_at' => now(),
            ]);

            return compact('success', 'duplicate', 'skipped', 'errors');
        }, 3);
    }
}
