<?php

namespace App\Repositories\Logs;

use App\Models\Authentication\LoginStatus;
use App\Models\Logs\UserLog;
use App\Models\Logs\UserLogArchive;
use App\Repositories\Interfaces\Logs\UserLogRepositoryInterface;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;

class UserLogRepository implements UserLogRepositoryInterface
{
    /** @var list<int>|null */
    private ?array $loginStatusIds = null;

    /** @var array<string, int>|null */
    private ?array $loginStatusNames = null;

    /** @var array<int, string>|null */
    private ?array $loginStatusLabels = null;

    public function createLog(
        ?int $userId,
        int $loginStatusId,
        ?string $ipAddress,
        string $device
    ): UserLog {
        $timestamp = Carbon::now(config('app.timezone'));
        $address = $ipAddress !== null && $ipAddress !== '' ? $ipAddress : '0.0.0.0';

        return UserLog::create([
            'user_id' => $userId,
            'login_time' => $timestamp->copy()->format('Y-m-d H:i:s'),
            'logout_time' => $timestamp->copy()->format('Y-m-d H:i:s'),
            'login_status_id' => $this->resolveLoginStatusId($loginStatusId),
            'ip_address' => mb_substr($address, 0, 45),
            'device' => mb_substr($device, 0, 45),
        ]);
    }

    /**
     * The populated dump numbers Account Locked as 4 and has no Invalid
     * Credentials row or status 5. Match by label first so a reused id is not
     * written into the wrong row, then fall back to a status that exists.
     */
    private function resolveLoginStatusId(int $loginStatusId): int
    {
        $this->loadLoginStatuses();

        $names = [
            LoginStatus::SUCCESS => 'Success',
            LoginStatus::INVALID_PASSWORD => 'Invalid Password',
            LoginStatus::INVALID_USERNAME => 'Invalid Username',
            LoginStatus::INVALID_CREDENTIALS => 'Invalid Credentials',
            LoginStatus::ACCOUNT_LOCKED => 'Account Locked',
        ];

        $name = $names[$loginStatusId] ?? null;
        $nameMap = $this->loginStatusNames ?? [];

        if ($name !== null && isset($nameMap[$name])) {
            return $nameMap[$name];
        }

        $labels = $this->loginStatusLabels ?? [];
        $idExists = in_array($loginStatusId, $this->loginStatusIds ?? [], true);
        $labelMatches = $name === null || ($labels[$loginStatusId] ?? null) === $name;

        if ($idExists && $labelMatches) {
            return $loginStatusId;
        }

        if ($loginStatusId === LoginStatus::INVALID_CREDENTIALS && isset($nameMap['Invalid Password'])) {
            return $nameMap['Invalid Password'];
        }

        if (isset($nameMap['Account Locked'])) {
            return $nameMap['Account Locked'];
        }

        if (isset($nameMap['Invalid Password'])) {
            return $nameMap['Invalid Password'];
        }

        return $loginStatusId;
    }

    private function loadLoginStatuses(): void
    {
        if ($this->loginStatusIds !== null) {
            return;
        }

        $rows = LoginStatus::query()->get(['login_status_id', 'login_status']);
        $this->loginStatusIds = $rows->pluck('login_status_id')->map(fn ($id) => (int) $id)->all();
        $this->loginStatusNames = $rows->mapWithKeys(
            fn ($row) => [(string) $row->login_status => (int) $row->login_status_id]
        )->all();
        $this->loginStatusLabels = $rows->mapWithKeys(
            fn ($row) => [(int) $row->login_status_id => (string) $row->login_status]
        )->all();
    }

    public function updateLogoutTime(int $userLogId, Carbon $logoutTime): void
    {
        $value = $logoutTime
            ->copy()
            ->setTimezone(config('app.timezone'))
            ->format('Y-m-d H:i:s');

        UserLog::where('user_log_id', $userLogId)->update(['logout_time' => $value]);
    }

    /**
     * @return Collection<int, UserLog>
     */
    public function closeOpenSuccessLogsBefore(int $userId, int $currentUserLogId, Carbon $logoutTime): Collection
    {
        $value = $logoutTime
            ->copy()
            ->setTimezone(config('app.timezone'))
            ->format('Y-m-d H:i:s');

        $openLogs = UserLog::query()
            ->where('user_id', $userId)
            ->where('login_status_id', LoginStatus::SUCCESS)
            ->where('user_log_id', '<', $currentUserLogId)
            ->whereColumn('logout_time', 'login_time')
            ->get();

        if ($openLogs->isEmpty()) {
            return $openLogs;
        }

        UserLog::query()
            ->whereIn('user_log_id', $openLogs->pluck('user_log_id'))
            ->update(['logout_time' => $value]);

        $openLogs->each(function (UserLog $log) use ($logoutTime): void {
            $log->logout_time = $logoutTime->copy()->setTimezone(config('app.timezone'));
        });

        return $openLogs;
    }

    public function countRecentFailedAttempts(int $userId, int $withinMinutes): int
    {
        if ($withinMinutes <= 0) {
            return 0;
        }

        $threshold = Carbon::now(config('app.timezone'))->subMinutes($withinMinutes);

        return UserLog::query()
            ->where('user_id', $userId)
            ->where('login_status_id', LoginStatus::INVALID_PASSWORD)
            ->where('login_time', '>=', $threshold->format('Y-m-d H:i:s'))
            ->count();
    }

    /**
     * When the account was most recently locked, whether by repeated failed
     * logins or by an administrator setting the status to Locked.
     */
    public function getLastLockTime(int $userId): ?Carbon
    {
        $log = UserLog::query()
            ->where('user_id', $userId)
            ->where('login_status_id', $this->resolveLoginStatusId(LoginStatus::ACCOUNT_LOCKED))
            ->latest('login_time')
            ->first();

        return $log?->login_time?->setTimezone(config('app.timezone'));
    }

    /**
     * @return Collection<int, UserLog|UserLogArchive>
     */
    public function all(string $source = 'active'): Collection
    {
        $model = $source === 'archive' ? UserLogArchive::class : UserLog::class;

        return $model::query()
            ->with(['user', 'loginStatus'])
            ->orderByDesc('login_time')
            ->get();
    }
}
