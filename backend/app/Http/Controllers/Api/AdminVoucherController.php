<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Services\VoucherService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminVoucherController extends Controller
{
    public function __construct(private readonly VoucherService $vouchers) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in([Voucher::ACTIVE, Voucher::INACTIVE])],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ], [
            'status.in' => 'Trạng thái voucher không hợp lệ.',
            'search.string' => 'Từ khóa tìm kiếm không hợp lệ.',
            'search.max' => 'Từ khóa tìm kiếm tối đa 100 ký tự.',
            'per_page.integer' => 'Số dòng mỗi trang phải là số nguyên.',
            'per_page.min' => 'Số dòng mỗi trang tối thiểu là 5.',
            'per_page.max' => 'Số dòng mỗi trang tối đa là 100.',
        ]);
        $now = now();

        $page = Voucher::query()
            ->withCount([
                'redemptions as held_count' => fn ($query) => $query
                    ->where('status', VoucherRedemption::HELD)
                    ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now)),
                'redemptions as consumed_count' => fn ($query) => $query->where('status', VoucherRedemption::CONSUMED),
            ])
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(fn ($query) => $query
                ->where('code', 'like', "%{$search}%")
                ->orWhere('name', 'like', "%{$search}%")))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 20);

        return response()->json(['data' => $page]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $data += [
            'min_order_amount' => 0,
            'status' => Voucher::ACTIVE,
        ];
        $voucher = Voucher::query()->create($data)->fresh();

        return response()->json([
            'message' => "Đã tạo voucher “{$voucher->code}”.",
            'data' => $voucher,
        ], 201);
    }

    public function update(Request $request, Voucher $voucher): JsonResponse
    {
        $updated = DB::transaction(function () use ($request, $voucher): Voucher {
            $locked = Voucher::query()->lockForUpdate()->findOrFail($voucher->id);
            $data = $this->validated($request, $locked);

            if (array_key_exists('usage_limit', $data) && $data['usage_limit'] !== null) {
                $occupied = $this->vouchers->activeOccupancy($locked);
                if ((int) $data['usage_limit'] < $occupied) {
                    throw ValidationException::withMessages([
                        'usage_limit' => "Giới hạn lượt không được thấp hơn {$occupied} lượt đang giữ hoặc đã sử dụng.",
                    ]);
                }
            }

            $locked->update($data);

            return $locked->fresh();
        });

        return response()->json([
            'message' => "Đã cập nhật voucher “{$updated->code}”.",
            'data' => $updated,
        ]);
    }

    public function destroy(Voucher $voucher): JsonResponse
    {
        $result = DB::transaction(function () use ($voucher): array {
            $locked = Voucher::query()->lockForUpdate()->findOrFail($voucher->id);
            $referenced = $locked->redemptions()->exists()
                || $locked->quotations()->exists()
                || Invoice::query()->where('voucher_id', $locked->id)->exists();

            if ($referenced) {
                $locked->update(['status' => Voucher::INACTIVE]);

                return [
                    'message' => "Voucher “{$locked->code}” đã được tham chiếu nên đã chuyển sang INACTIVE, không xóa dữ liệu lịch sử.",
                ];
            }

            $locked->delete();

            return ['message' => "Đã xóa voucher “{$locked->code}”."];
        });

        return response()->json($result);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Voucher $voucher = null): array
    {
        if ($request->exists('code')) {
            $request->merge(['code' => $this->vouchers->normalizeCode((string) $request->input('code'))]);
        }

        $required = $voucher === null ? 'required' : 'sometimes|required';
        $uniqueCode = Rule::unique('vouchers', 'code');
        if ($voucher !== null) {
            $uniqueCode->ignore($voucher->id);
        }
        $data = $request->validate([
            'code' => [$required, 'string', 'max:30', 'regex:/\A[A-Z0-9_-]+\z/', $uniqueCode],
            'name' => [$required, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'discount_type' => [$required, Rule::in([Voucher::PERCENT, Voucher::FIXED])],
            'discount_value' => [$required, 'numeric', 'gt:0'],
            'max_discount_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'min_order_amount' => ['sometimes', 'numeric', 'min:0'],
            'usage_limit' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'status' => ['sometimes', 'required', Rule::in([Voucher::ACTIVE, Voucher::INACTIVE])],
        ], [
            'code.required' => 'Vui lòng nhập mã voucher.',
            'code.string' => 'Mã voucher không hợp lệ.',
            'code.max' => 'Mã voucher tối đa 30 ký tự.',
            'code.regex' => 'Mã voucher chỉ gồm chữ A–Z, số, dấu gạch dưới hoặc dấu gạch ngang.',
            'code.unique' => 'Mã voucher đã tồn tại.',
            'name.required' => 'Vui lòng nhập tên voucher.',
            'name.string' => 'Tên voucher không hợp lệ.',
            'name.max' => 'Tên voucher tối đa 255 ký tự.',
            'description.string' => 'Mô tả voucher không hợp lệ.',
            'discount_type.required' => 'Vui lòng chọn loại giảm giá.',
            'discount_type.in' => 'Loại giảm giá phải là PERCENT hoặc FIXED.',
            'discount_value.required' => 'Vui lòng nhập giá trị giảm.',
            'discount_value.numeric' => 'Giá trị giảm phải là số.',
            'discount_value.gt' => 'Giá trị giảm phải lớn hơn 0.',
            'max_discount_amount.numeric' => 'Mức giảm tối đa phải là số.',
            'max_discount_amount.min' => 'Mức giảm tối đa không được âm.',
            'min_order_amount.numeric' => 'Giá trị đơn hàng tối thiểu phải là số.',
            'min_order_amount.min' => 'Giá trị đơn hàng tối thiểu không được âm.',
            'usage_limit.integer' => 'Giới hạn lượt sử dụng phải là số nguyên.',
            'usage_limit.min' => 'Giới hạn lượt sử dụng không được âm.',
            'starts_at.date' => 'Thời điểm bắt đầu không hợp lệ.',
            'expires_at.date' => 'Thời điểm kết thúc không hợp lệ.',
            'status.required' => 'Vui lòng chọn trạng thái voucher.',
            'status.in' => 'Trạng thái voucher không hợp lệ.',
        ]);

        $startsAt = array_key_exists('starts_at', $data) ? $data['starts_at'] : $voucher?->starts_at;
        $expiresAt = array_key_exists('expires_at', $data) ? $data['expires_at'] : $voucher?->expires_at;
        if ($startsAt !== null && $expiresAt !== null
            && CarbonImmutable::parse($expiresAt)->lessThanOrEqualTo(CarbonImmutable::parse($startsAt))) {
            throw ValidationException::withMessages([
                'expires_at' => 'Thời điểm kết thúc phải sau thời điểm bắt đầu.',
            ]);
        }

        return $data;
    }
}
