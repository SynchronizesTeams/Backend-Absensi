<?php

namespace App\Services;

use App\Models\Absensi;
use App\Models\JadwalGuru;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

class GuruKehadiranReportService
{
    private const DAY_NAMES = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
    ];

    public function build(Carbon $start, Carbon $end, ?string $role = null): array
    {
        $grid = $this->buildGrid($start, $end, $role);
        $detail = collect();

        foreach ($grid['teachers'] as $teacher) {
            foreach ($grid['dates'] as $dateKey => $date) {
                $day = $teacher['days'][$dateKey];
                if (!$day['required'] && !$day['attendance']) {
                    continue;
                }

                $detail->push([
                    'Tanggal' => $date->format('d-m-Y'),
                    'Hari' => self::DAY_NAMES[$date->dayOfWeekIso],
                    'Nama Guru' => $teacher['name'],
                    'Kode Guru' => $teacher['code'],
                    'Role' => $teacher['role'] ?? '-',
                    'Jadwal' => $day['required'] ? 'Wajib' : 'Opsional / Tidak terjadwal',
                    'Status' => $day['status'],
                    'Jam Masuk' => $day['in'] ?: '-',
                    'Keterangan' => $day['attendance']?->keterangan ?? '-',
                ]);
            }
        }

        return [
            'detail' => $detail,
            'summary' => collect($grid['summary']),
            'role' => $grid['role'] ?? null,
        ];
    }

    /**
     * Struktur data yang dipakai oleh template Excel.
     * Hari tanpa jadwal dan tanpa absensi sengaja dikosongkan.
     */
    public function buildGrid(Carbon $start, Carbon $end, ?string $role = null): array
    {
        $end = $end->greaterThan(now()) ? now()->copy()->startOfDay() : $end->copy()->startOfDay();
        $start = $start->copy()->startOfDay();
        $role = $this->normalizeRole($role);

        if ($start->greaterThan($end)) {
            return ['dates' => [], 'teachers' => [], 'summary' => [], 'role' => $role];
        }

        $dates = [];
        foreach (CarbonPeriod::create($start, $end) as $date) {
            $date = Carbon::instance($date);
            if ($date->dayOfWeekIso <= 6) {
                $dates[$date->toDateString()] = $date;
            }
        }

        $schedules = JadwalGuru::with('hari')->orderBy('id')->get();

        // Jadwal memakai kode internal (21, 14, ...), sedangkan users.no_induk berisi NIP.
        // Jadi kode saja tidak cukup: cocokkan juga lewat nama guru (core name + token).
        $users = User::query()->get();
        $usersByCode = $users->keyBy(fn ($user) => (string) $user->no_induk);
        $userMatchCache = [];

        $absences = Absensi::whereBetween('tgl_masuk', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->groupBy(fn ($absence) => (string) $absence->user_id . '|' . Carbon::parse($absence->tgl_masuk)->toDateString());

        $absenceUserIds = $absences->flatten()->pluck('user_id')->filter()->map(fn ($value) => (string) $value)->unique();
        $absenceUsersQuery = User::whereIn('user_id', $absenceUserIds);
        if ($role !== null) {
            $absenceUsersQuery->where('role', $role);
        }
        $absenceUsers = $absenceUsersQuery->get()->keyBy(fn ($user) => (string) $user->user_id);

        $teachers = [];
        $scheduleByDay = [];
        // Jadwal guru hanya relevan untuk role guru (atau tanpa filter role).
        $includeSchedules = $role === null || $role === 'guru';
        foreach ($includeSchedules ? $schedules : collect() as $schedule) {
            $dayName = strtolower((string) ($schedule->hari?->hari ?? ''));
            $cacheKey = $this->normalizeName($schedule->nama_guru) . '|' . $schedule->kode_guru;
            if (!array_key_exists($cacheKey, $userMatchCache)) {
                $userMatchCache[$cacheKey] = $this->matchUser($users, $usersByCode, (string) $schedule->kode_guru, $schedule->nama_guru);
            }
            $user = $userMatchCache[$cacheKey];

            // Filter role: jadwal yang tidak bisa dipetakan ke user hanya dipakai saat role guru.
            if ($role !== null && $user !== null && $user->role !== $role) {
                continue;
            }
            if ($role !== null && $user === null && $role !== 'guru') {
                continue;
            }

            $identity = $user?->user_id
                ? 'user:' . $user->user_id
                : 'schedule:' . $schedule->kode_guru . ':' . $schedule->nama_guru;

            if (!isset($teachers[$identity])) {
                $teachers[$identity] = [
                    'name' => $user?->name ?? $schedule->nama_guru,
                    'code' => (string) $schedule->kode_guru,
                    'role' => $user?->role ?? 'guru',
                    'days' => [],
                ];
            }

            $scheduleByDay[$dayName][$identity] = $schedule;
        }

        // Role selain guru tidak punya jadwal wajib, jadi seluruh user role tersebut
        // ditampilkan agar rekap per role (dan full semua role) tetap lengkap.
        if ($role !== 'guru') {
            $nonGuruUsers = $role === null
                ? $users->where('role', '!=', 'guru')
                : $users->where('role', $role);

            foreach ($nonGuruUsers as $user) {
                $identity = 'user:' . $user->user_id;
                if (!isset($teachers[$identity])) {
                    $teachers[$identity] = [
                        'name' => $user->name,
                        'code' => (string) $user->no_induk,
                        'role' => $user->role,
                        'days' => [],
                    ];
                }
            }
        }

        // Guru yang tidak memiliki jadwal tetapi melakukan absensi tetap tampil sebagai opsional.
        foreach ($absenceUsers as $user) {
            $identity = 'user:' . $user->user_id;
            if (!isset($teachers[$identity])) {
                $teachers[$identity] = [
                    'name' => $user->name,
                    'code' => (string) $user->no_induk,
                    'role' => $user->role,
                    'days' => [],
                ];
            }
        }

        $summary = [];
        foreach ($teachers as $identity => &$teacher) {
            $summary[$identity] = [
                'Nama Guru' => $teacher['name'],
                'Kode Guru' => $teacher['code'],
                'Role' => $teacher['role'] ?? '-',
                'H' => 0,
                'DL' => 0,
                'S' => 0,
                'I' => 0,
                'A' => 0,
                'Freq' => 0,
                'Menit' => 0,
                '% Hadir' => 0,
                '_wajib' => 0,
                '_hadir_wajib' => 0,
            ];

            foreach ($dates as $dateKey => $date) {
                $dayName = strtolower(self::DAY_NAMES[$date->dayOfWeekIso]);
                $schedule = $scheduleByDay[$dayName][$identity] ?? null;
                $attendance = $this->attendanceFor($absences, $this->identityUserId($identity), $dateKey);

                // Role non-guru tidak punya jadwal shift di tabel jadwal_gurus,
                // sehingga seluruh hari kerja pada periode dianggap wajib.
                $requireAllDays = ($teacher['role'] ?? 'guru') !== 'guru';
                $required = $schedule !== null || $requireAllDays;

                if ($required) {
                    $summary[$identity]['_wajib']++;
                    $day = $this->requiredDay($attendance);
                    $this->countSummary($summary[$identity], $day);
                    if (in_array($day['status'], ['H', 'DL']) || str_starts_with($day['status'], 'T(')) {
                        $summary[$identity]['_hadir_wajib']++;
                    }
                } elseif ($attendance) {
                    // Absensi pada hari yang tidak wajib tetap dihitung sebagai H,
                    // tetapi tidak menambah denominator persentase.
                    $day = $this->optionalDay($attendance);
                    $this->countSummary($summary[$identity], $day);
                } else {
                    $day = $this->emptyDay();
                }

                $teacher['days'][$dateKey] = $day;
            }

            $required = $summary[$identity]['_wajib'];
            $summary[$identity]['% Hadir'] = $required > 0
                ? min(100, round(($summary[$identity]['_hadir_wajib'] / $required) * 100, 2))
                : 0;
            unset($summary[$identity]['_wajib'], $summary[$identity]['_hadir_wajib']);
        }
        unset($teacher);

        return [
            'dates' => $dates,
            'teachers' => array_values($teachers),
            'summary' => array_values($summary),
            'role' => $role,
        ];
    }

    /**
     * Normalisasi filter role: kosong / all / semua berarti tanpa filter.
     */
    public function normalizeRole(?string $role): ?string
    {
        $role = strtolower(trim((string) $role));

        return in_array($role, ['', 'all', 'semua', 'full'], true) ? null : $role;
    }

    private function attendanceFor(Collection $absences, string $userId, string $date): ?Absensi
    {
        if ($userId === '') {
            return null;
        }

        return $absences->get($userId . '|' . $date)?->first();
    }

    private function requiredDay(?Absensi $attendance): array
    {
        if (!$attendance) {
            return $this->emptyDay('A');
        }

        $status = strtolower((string) $attendance->keterangan_masuk);
        if ($status === 'dinas luar') {
            return $this->day('DL', $attendance);
        }
        if ($status === 'sakit') {
            return $this->day('S', $attendance);
        }
        if ($status === 'izin') {
            return $this->day('I', $attendance);
        }
        if ($status === 'cuti' || $status === 'tidak hadir') {
            return $this->day($status === 'cuti' ? 'C' : 'A', $attendance);
        }

        $late = $this->lateMinutes($attendance->jam_masuk);
        return $this->day($late > 0 ? 'T(' . $late . 'm)' : 'H', $attendance, $late);
    }

    private function optionalDay(Absensi $attendance): array
    {
        return $this->day('H', $attendance, 0, false);
    }

    private function emptyDay(string $status = ''): array
    {
        return ['status' => $status, 'in' => '', 'out' => '', 'late' => 0, 'attendance' => null, 'required' => $status !== ''];
    }

    private function day(string $status, Absensi $attendance, int $late = 0, bool $required = true): array
    {
        return [
            'status' => $status,
            'in' => $attendance->jam_masuk ? substr((string) $attendance->jam_masuk, 0, 5) : '',
            'out' => $attendance->jam_pulang ? substr((string) $attendance->jam_pulang, 0, 5) : '',
            'late' => $late,
            'attendance' => $attendance,
            'required' => $required,
        ];
    }

    private function countSummary(array &$summary, array $day): void
    {
        $status = $day['status'];
        $summary['H'] += in_array($status, ['H']) || str_starts_with($status, 'T(') ? 1 : 0;
        $summary['DL'] += $status === 'DL' ? 1 : 0;
        $summary['S'] += $status === 'S' ? 1 : 0;
        $summary['I'] += $status === 'I' ? 1 : 0;
        $summary['A'] += $status === 'A' ? 1 : 0;
        $summary['Freq'] += $day['late'] > 0 ? 1 : 0;
        $summary['Menit'] += $day['late'];
    }

    private function lateMinutes(?string $time): int
    {
        if (!$time) {
            return 0;
        }

        [$hour, $minute] = array_map('intval', explode(':', substr($time, 0, 5)));
        return max(0, (($hour * 60) + $minute) - (7 * 60 + 30));
    }
    private function identityUserId(string $identity): string
    {
        return str_starts_with($identity, 'user:') ? substr($identity, 5) : '';
    }

    private function normalizeName(?string $name): string
    {
        $name = strtolower(trim((string) $name));
        $name = preg_replace('/[^a-z0-9]+/', ' ', $name) ?? '';

        return trim(preg_replace('/\s+/', ' ', $name) ?? '');
    }

    private function nameCore(?string $name): string
    {
        // Nama sebelum koma (tanpa gelar) biasanya cukup unik.
        $beforeComma = explode(',', (string) $name, 2)[0];

        return $this->normalizeName($beforeComma);
    }

    private function nameTokens(?string $name): array
    {
        $stop = [
            'pd', 'kom', 'hi', 'ma', 'se', 'mm', 'sn', 'tp', 'ak', 'gr', 'tr',
            'psi', 'sos', 'kel', 'mat', 'si', 'ssi', 'st', 'mt', 'mph', 'drs',
            'dr', 'spd', 'ssos', 'spsi', 'skom', 'sip', 'sh', 'shum',
        ];

        return collect(explode(' ', $this->normalizeName($name)))
            ->reject(fn ($token) => $token === '' || strlen($token) <= 1 || in_array($token, $stop, true))
            ->values()
            ->all();
    }

    private function matchUser(Collection $users, Collection $usersByCode, string $code, ?string $name): ?User
    {
        if ($code !== '' && $usersByCode->has($code)) {
            return $usersByCode->get($code);
        }

        $full = $this->normalizeName($name);
        $core = $this->nameCore($name);

        foreach ($users as $user) {
            if ($this->normalizeName($user->name) === $full) {
                return $user;
            }
        }

        if ($core !== '') {
            foreach ($users as $user) {
                if ($this->nameCore($user->name) === $core) {
                    return $user;
                }
            }
        }

        // Fuzzy terbatas: hanya cocokkan bila seluruh token nama (tanpa gelar)
        // merupakan bagian dari nama user. Mencegah salah cocok antar guru.
        $scheduleTokens = $this->nameTokens($name);
        if (empty($scheduleTokens)) {
            return null;
        }

        $best = null;
        $bestScore = 0.0;
        foreach ($users as $user) {
            $userTokens = $this->nameTokens($user->name);
            if (empty($userTokens)) {
                continue;
            }

            $shared = count(array_intersect($scheduleTokens, $userTokens));
            if ($shared === 0) {
                continue;
            }

            $score = $shared / min(count($scheduleTokens), count($userTokens));
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $user;
            }
        }

        return $bestScore >= 0.99 ? $best : null;
    }
}
