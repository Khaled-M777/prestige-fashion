<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * فصل الفروع بالكامل (إعداد branch_isolation):
 * كل فرع بيشوف منتجاته وأقسامه وعروضه وعملاؤه ومورديه ومصروفاته وموظفينه بس (+ اللي متعلّم "مشترك").
 * الفرع الحالي = X-Branch-Id (لو مسموح للمستخدم) أو فرعه الوحيد. المالك من غير فرع محدد / التقارير المجمّعة = الكل.
 */
class BranchContext
{
    private ?bool $enabled = null;

    private ?int $tenant = null;

    private int|false|null $branch = null;

    private bool $bypass = false;

    private ?int $req = null; // الكاش بيتعمل من أول وجديد مع كل طلب

    public static function get(): self
    {
        return app(self::class);
    }

    public function enabled(): bool
    {
        $tid = app(CurrentTenant::class)->id();
        if (! $tid) {
            return false;
        }
        $rid = request() ? spl_object_id(request()) : 0;
        if ($this->enabled === null || $this->tenant !== $tid || $this->req !== $rid) {
            $this->req = $rid;
            $raw = DB::table('tenants')->where('id', $tid)->value('settings');
            $s = is_string($raw) ? json_decode($raw, true) : (array) $raw;
            $this->enabled = (bool) ($s['branch_isolation'] ?? false);
            $this->tenant = $tid;
            $this->branch = null;
        }

        return $this->enabled;
    }

    /** يتنادى بعد تغيير الإعداد في نفس الطلب */
    public function forget(): void
    {
        $this->enabled = null;
        $this->branch = null;
    }

    /** الفرع اللي البيانات بتتفلتر عليه (null = من غير فلترة) */
    public function branch(): ?int
    {
        if ($this->bypass || ! $this->enabled()) {
            return null;
        }
        // التقارير ليها فلتر فروع خاص بيها (المالك يقدر يشوف كل الفروع مجمّعة)
        if (request()?->is('api/reports/*')) {
            return null;
        }
        if ($this->branch === null) {
            $user = auth()->user();
            $b = $user ? app(\App\Services\SalesService::class)->activeBranchId($user) : null;
            if (! $b && $user && ! $user->is_owner) {
                $b = $user->branches()->value('branches.id');
            }
            $this->branch = $b ? (int) $b : false;
        }

        return $this->branch ?: null;
    }

    /** تنفيذ كود من غير فلترة الفروع (التقارير المجمّعة، الموقع، الأوامر) */
    public function withoutIsolation(callable $fn)
    {
        $prev = $this->bypass;
        $this->bypass = true;
        try {
            return $fn();
        } finally {
            $this->bypass = $prev;
        }
    }

    public function bypass(bool $on = true): void
    {
        $this->bypass = $on;
    }

    /** الفرع اللي السجل الجديد بيتربط بيه */
    public function newScope(): int
    {
        return $this->branch() ?? 0;
    }

    /** ينفع الفرع ده يستخدم سجل متعلّم بالـ scope ده؟ */
    public function allows(?int $scope, ?int $branchId): bool
    {
        return ! $this->enabled() || ! $scope || ! $branchId || (int) $scope === (int) $branchId;
    }
}
