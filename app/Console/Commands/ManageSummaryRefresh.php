<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class ManageSummaryRefresh extends Command
{
    public const LOCK = 'base-imis-summary-refresh';

    protected $signature = 'summaries:refresh {action=work : enable, work, retry, or disable}';

    protected $description = 'Manage and process database-triggered summary refresh requests';

    private const TABLE = 'public.imis_summary_refresh_requests';
    private const MAX_ATTEMPTS = 3;
    private const NOTIFICATION_ROLES = [
        'Municipality - Super Admin',
        'Municipality - IT Admin',
        'Super Admin',
    ];
    private const SUMMARIES = [
        'roadline' => 'road length totals',
        'buildings' => 'building summaries',
        'containments' => 'containment counts',
        'builtupperwardsummary' => 'ward-level containment statistics for built-up areas',
        'landusesummary' => 'land-use statistics',
    ];

    // Check whether the summary refresh queue table exists.
    public static function enabled(): bool
    {
        return DB::selectOne("SELECT to_regclass('public.imis_summary_refresh_requests') IS NOT NULL AS enabled")->enabled;
    }

    // Run the requested queue action or process pending refreshes.
    public function handle(): int
    {
        $action = $this->argument('action');
        if (!in_array($action, ['enable', 'work', 'retry', 'disable'], true)) {
            $this->error('Expected enable, work, retry, or disable.');
            return self::FAILURE;
        }

        if ($action === 'work' && !self::enabled()) {
            return self::SUCCESS;
        }

        if ($action === 'work') {
            foreach (self::SUMMARIES as $key => $label) {
                $this->process($key, $label);
            }
            return self::SUCCESS;
        }

        DB::transaction(function () use ($action) {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [self::LOCK]);
            if ($action === 'enable') {
                $this->enable();
            } elseif ($action === 'disable' && self::enabled()) {
                $this->disable();
            } elseif ($action === 'retry' && self::enabled()) {
                DB::table(self::TABLE)->whereColumn('revision', '>', 'completed_revision')
                    ->update(['attempts' => 0]);
            }
        });

        return self::SUCCESS;
    }

    // Save the original trigger functions and install the queue and refresh routines.
    private function enable(): void
    {
        if (self::enabled()) {
            throw new RuntimeException('The summary queue is already enabled.');
        }

        if ($this->eligibleRecipients()->isEmpty()) {
            throw new RuntimeException('Assign at least one active user to a summary notification role before enabling the queue.');
        }
        DB::statement('LOCK TABLE building_info.buildings, fsm.containments, utility_info.roads IN SHARE ROW EXCLUSIVE MODE');

        DB::statement(<<<'SQL'
            CREATE TABLE public.imis_summary_refresh_requests (
                summary text PRIMARY KEY,
                original_definition text NOT NULL,
                revision bigint NOT NULL DEFAULT 1,
                completed_revision bigint NOT NULL DEFAULT 0,
                announced_revision bigint NOT NULL DEFAULT 0,
                attempts integer NOT NULL DEFAULT 0,
                requested_at timestamptz NOT NULL DEFAULT now()
            )
            SQL);

        foreach (self::SUMMARIES as $key => $label) {
            $original = "public.fnc_set_{$key}";
            $routine = "public.imis_refresh_{$key}";
            $definition = DB::selectOne(<<<'SQL'
                SELECT p.prosrc AS body, pg_get_functiondef(p.oid) AS ddl
                FROM pg_proc p
                JOIN pg_language l ON l.oid = p.prolang
                WHERE p.oid = to_regprocedure(?)
                  AND l.lanname = 'plpgsql' AND p.prorettype = 'trigger'::regtype
                  AND EXISTS (
                    SELECT FROM pg_trigger t
                    WHERE t.tgfoid = p.oid AND NOT t.tgisinternal
                      AND t.tgenabled IN ('O', 'A')
                  )
                SQL, [$original . '()']);

            if (!$definition) {
                throw new RuntimeException("Install the original synchronous function for {$label} before enabling the queue.");
            }
            $body = $definition->body;
            if ($key === 'roadline' && preg_match('/\bTG_OP\b/i', $body)) {
                // The earlier rehearsal-only guard uses OLD/NEW. Use the
                // original calculation for full background refreshes.
                $sql = config('fnc_n_tgr.gridsnwardpl_roadline.fnc_set_roadline');
                if (!preg_match('/AS \$\$(.*?)\$\$/is', $sql, $parts)) {
                    throw new RuntimeException('Could not read the original road calculation.');
                }
                $body = $parts[1];
            }
            if (preg_match('/\b(?:TG_\w+|NEW\s*\.|OLD\s*\.)/i', $body)) {
                throw new RuntimeException("The installed {$label} function still requires trigger context.");
            }
            $body = preg_replace('/\bRETURN\s+NULL\s*;/i', 'RETURN;', $body);
            DB::unprepared("CREATE FUNCTION {$routine}() RETURNS void LANGUAGE plpgsql AS \$imis_refresh\${$body}\$imis_refresh\$");

            DB::table(self::TABLE)->insert([
                'summary' => $key,
                'original_definition' => $definition->ddl,
            ]);

            DB::unprepared(<<<SQL
                CREATE OR REPLACE FUNCTION {$original}() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog AS \$enqueue\$
                BEGIN
                    UPDATE public.imis_summary_refresh_requests
                    SET revision = revision + 1, requested_at = clock_timestamp()
                    WHERE summary = '{$key}';
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'Missing refresh request row for {$key}';
                    END IF;
                    RETURN NULL;
                END;
                \$enqueue\$
                SQL);
        }
        $this->info('Summary queue enabled. Start Laravel scheduling to process requests.');
    }

    // Refresh all summaries, restore the original trigger functions, and remove the queue.
    private function disable(): void
    {
        // Drain committed writes synchronously after blocking new source writes.
        DB::statement('LOCK TABLE building_info.buildings, fsm.containments, utility_info.roads IN SHARE ROW EXCLUSIVE MODE');
        foreach (self::SUMMARIES as $key => $label) {
            $request = DB::table(self::TABLE)->where('summary', $key)->first();
            DB::select("SELECT public.imis_refresh_{$key}()");
            DB::unprepared($request->original_definition);
            DB::statement("DROP FUNCTION public.imis_refresh_{$key}()");
        }
        DB::statement('DROP TABLE public.imis_summary_refresh_requests');
        $this->info('Synchronous summary triggers restored and totals refreshed.');
    }

    // Announce and run a pending refresh, then record success or a failed attempt.
    private function process(string $key, string $label): void
    {
        $label = match ($key) {
            'roadline', 'buildings', 'containments' => "{$label} in Summarized Grids and Ward Wise Info",
            'landusesummary' => 'the Containment Types by Land Use chart (FSM Dashboard)',
            default => $label,
        };

        // Commit the queued alert separately so it is visible during refresh.
        DB::transaction(function () use ($key, $label) {
            if (!$this->lockWorker() || !self::enabled()) {
                return;
            }
            $request = $this->pending($key);
            if ($request && (int) $request->announced_revision <= (int) $request->completed_revision) {
                $this->notify($request, "Refresh queued for {$label}.");
                DB::table(self::TABLE)->where('summary', $key)
                    ->update(['announced_revision' => $request->revision]);
            }
        });

        DB::transaction(function () use ($key, $label) {
            if (!$this->lockWorker() || !self::enabled()) {
                return;
            }
            $request = $this->pending($key);
            if (!$request || (int) $request->announced_revision <= (int) $request->completed_revision) {
                return;
            }

            try {
                DB::transaction(function () use ($key, $label, $request) {
                    DB::statement("SET LOCAL lock_timeout = '3s'");
                    DB::statement("SET LOCAL statement_timeout = '45s'");
                    DB::select("SELECT public.imis_refresh_{$key}()");
                    $this->notify($request, "Refreshed {$label}.");
                    DB::table(self::TABLE)->where('summary', $key)->update([
                        'completed_revision' => $request->revision,
                        'attempts' => 0,
                    ]);
                });
            } catch (Throwable $exception) {
                report($exception);
                $attempts = $request->attempts + 1;
                $maxAttempts = self::MAX_ATTEMPTS;
                $retry = $attempts < $maxAttempts
                    ? 'The system will retry automatically.'
                    : 'Automatic retries stopped. Check the application log, then run php artisan summaries:refresh retry.';
                $this->notify($request, "Could not refresh {$label} (attempt {$attempts} of {$maxAttempts}). {$retry}");
                DB::table(self::TABLE)->where('summary', $key)->update(['attempts' => $attempts]);
            }
        });
    }

    // Try to acquire the queue advisory lock for the current transaction.
    private function lockWorker(): bool
    {
        return DB::selectOne('SELECT pg_try_advisory_xact_lock(hashtext(?)) AS acquired', [self::LOCK])->acquired;
    }

    // Find a pending refresh that has attempts remaining.
    private function pending(string $key): ?object
    {
        return DB::table(self::TABLE)->where('summary', $key)
            ->whereColumn('revision', '>', 'completed_revision')
            ->where('attempts', '<', self::MAX_ATTEMPTS)->first();
    }

    // Find active users with a web role eligible for refresh notifications.
    private function eligibleRecipients(): \Illuminate\Support\Collection
    {
        return User::query()
            ->where('status', 1)
            ->whereHas('roles', fn ($roles) => $roles
                ->where('guard_name', 'web')
                ->whereIn('name', self::NOTIFICATION_ROLES))
            ->pluck('id');
    }

    // Send an unread web notification to each eligible user.
    private function notify(object $request, string $message): void
    {
        $recipients = $this->eligibleRecipients();
        if ($recipients->isEmpty()) {
            Log::warning('Summary queue has no eligible administrator recipients.', ['summary' => $request->summary]);
        }
        foreach ($recipients as $id) {
            Notification::create(['user_id' => $id, 'message' => $message, 'mode' => 'web', 'status' => false]);
        }
    }
}
