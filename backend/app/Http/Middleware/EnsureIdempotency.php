<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class EnsureIdempotency
{
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $key = trim((string) $request->header('Idempotency-Key'));

        if ($key === '') {
            return $next($request);
        }

        if (mb_strlen($key) > 100) {
            return response()->json([
                'message' => 'Idempotency-Key không được vượt quá 100 ký tự.',
            ], 422);
        }

        $account = $request->user();
        $hash = hash('sha256', $this->requestPayload($request));
        $attributes = [
            'account_id' => $account->id,
            'idempotency_key' => $key,
            'request_method' => $request->method(),
            'request_path' => $request->path(),
        ];
        $record = [
            ...$attributes,
            'request_hash' => $hash,
            'expires_at' => now()->addHours(24),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if ($mode === 'atomic') {
            return $this->atomic($request, $next, $attributes, $record);
        }

        try {
            DB::table('idempotency_keys')->insert($record);
        } catch (QueryException) {
            $existing = DB::table('idempotency_keys')->where($attributes)->first();

            if ($existing === null) {
                throw new \RuntimeException('Không thể khởi tạo idempotency key.');
            }

            if (now()->greaterThan($existing->expires_at)) {
                DB::table('idempotency_keys')->where('id', $existing->id)->delete();
                DB::table('idempotency_keys')->insert($record);
            } elseif ($existing->request_hash !== $hash) {
                return response()->json([
                    'message' => 'Idempotency-Key đã được dùng cho request khác.',
                ], 409);
            } elseif ($existing->response_body === null || $existing->response_status === null) {
                return response()->json([
                    'message' => 'Request với Idempotency-Key này đang được xử lý.',
                ], 409);
            } else {
                return response($existing->response_body, $existing->response_status, [
                    'Content-Type' => 'application/json',
                ]);
            }
        }

        try {
            $response = $next($request);

            // Chỉ ghi nhớ kết quả thành công. Lỗi (422 khung giờ đầy, 409, 5xx…) thì xoá khoá để người dùng
            // sửa / thử lại với cùng khoá, không bị trả lại lỗi cũ hay báo "khoá đã dùng cho request khác".
            if (! $response->isSuccessful()) {
                DB::table('idempotency_keys')->where($attributes)->delete();

                return $response;
            }

            DB::table('idempotency_keys')
                ->where($attributes)
                ->update([
                    'response_status' => $response->getStatusCode(),
                    'response_body' => $response->getContent(),
                    'updated_at' => now(),
                ]);

            return $response;
        } catch (\Throwable $exception) {
            DB::table('idempotency_keys')->where($attributes)->delete();

            throw $exception;
        }
    }

    private function atomic(Request $request, Closure $next, array $attributes, array $record): Response
    {
        return DB::transaction(function () use ($request, $next, $attributes, $record): Response {
            $entries = DB::table('idempotency_keys');
            $inserted = $entries->insertOrIgnore($record);
            $existing = $entries->where($attributes)->lockForUpdate()->first();
            abort_if($existing === null, 500);
            abort_unless(hash_equals($existing->request_hash, $record['request_hash']), 409, 'Idempotency-Key đã được dùng cho request khác.');
            if (! $inserted) {
                abort_if($existing->response_status === null || $existing->response_body === null, 409, 'Request đang được xử lý.');

                return response($existing->response_body, $existing->response_status, ['Content-Type' => 'application/json']);
            }

            $response = $next($request);
            if (! $response->isSuccessful()) {
                $entries->delete();

                return $response;
            }
            $entries->update([
                'response_status' => $response->getStatusCode(),
                'response_body' => $response->getContent(),
                'updated_at' => now(),
            ]);

            return $response;
        }, 3);
    }

    private function requestPayload(Request $request): string
    {
        return json_encode([
            'method' => $request->method(),
            'path' => $request->path(),
            'payload' => $request->all(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
