<?php

namespace App\Http\Middleware;

use App\Support\CurrentTenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * عمليات الأوفلاين بتتبعت بهيدر X-Offline-Op (رقم مميز). أول مرة بتتنفذ وردّها بيتحفظ،
 * وأي مرة بعد كده بيرجع نفس الرد (حتى لو النت قطع قبل ما الجهاز يستلم الرد).
 */
class OfflineReplay
{
    public function handle(Request $request, Closure $next): Response
    {
        $uuid = (string) $request->header('X-Offline-Op');
        if ($uuid === '' || $request->isMethod('GET') || ! preg_match('/^[A-Za-z0-9\-]{8,64}$/', $uuid)) {
            return $next($request);
        }
        $tid = app(CurrentTenant::class)->id();

        $done = DB::table('offline_ops')->where('tenant_id', $tid)->where('uuid', $uuid)->first();
        if ($done && ((int) $done->user_id !== (int) $request->user()?->id || $done->method !== $request->method() || $done->path !== substr($request->path(), 0, 191))) {
            // نفس الرقم لعملية تانية أو لمستخدم تاني: مايرجعش رد حد تاني
            return response()->json(['message' => 'رقم العملية ده اتستخدم لعملية تانية.'], 409);
        }
        if ($done) {
            return response($done->response ?? '{}', $done->status, ['Content-Type' => 'application/json', 'X-Offline-Replayed' => '1']);
        }

        $response = $next($request);
        $status = $response->getStatusCode();

        // أخطاء السيرفر (5xx) مابتتحفظش عشان الجهاز يعيد المحاولة؛ أي رد تاني نهائي
        if ($status < 500) {
            try {
                DB::table('offline_ops')->insert([
                    'tenant_id' => $tid, 'user_id' => $request->user()?->id, 'uuid' => $uuid,
                    'method' => $request->method(), 'path' => substr($request->path(), 0, 191), 'status' => $status,
                    'response' => $response->getContent(),
                    'done_at' => \App\Support\Offline::at(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                // طلبين بنفس الرقم في نفس اللحظة: التاني بيرجّع رد الأول
                $done = DB::table('offline_ops')->where('tenant_id', $tid)->where('uuid', $uuid)->first();

                return response($done->response ?? '{}', $done->status, ['Content-Type' => 'application/json', 'X-Offline-Replayed' => '1']);
            }
        }

        return $response;
    }
}
