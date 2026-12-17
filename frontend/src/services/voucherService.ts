import { fetchApi } from "./api";

export type VoucherSnapshot = {
  code: string;
  name?: string;
  discount_type: "PERCENT" | "FIXED";
  discount_value: string;
  max_discount_amount: string | null;
  min_order_amount: string;
};

export type VoucherRedemption = {
  id: number;
  voucher_id: number;
  quotation_id: number;
  invoice_id: number | null;
  status: "HELD" | "CONSUMED" | "RELEASED";
  held_at: string;
  expires_at: string | null;
  consumed_at: string | null;
  released_at: string | null;
  release_reason: string | null;
  created_at: string;
  updated_at: string;
};

export type Voucher = {
  id: number;
  code: string;
  name: string;
  description: string | null;
  discount_type: "PERCENT" | "FIXED";
  discount_value: string;
  max_discount_amount: string | null;
  min_order_amount: string;
  usage_limit: number | null;
  starts_at: string | null;
  expires_at: string | null;
  status: "ACTIVE" | "INACTIVE";
  held_count: number;
  consumed_count: number;
  created_at: string;
  updated_at: string;
};

export type AdvisorVoucher = Pick<Voucher,
  "id" | "code" | "name" | "description" | "discount_type" | "discount_value"
  | "max_discount_amount" | "min_order_amount" | "usage_limit" | "expires_at"
>;

export type VoucherPayload = {
  code: string;
  name: string;
  description: string | null;
  discount_type: Voucher["discount_type"];
  discount_value: number;
  max_discount_amount: number | null;
  min_order_amount: number;
  usage_limit: number | null;
  starts_at: string | null;
  expires_at: string | null;
  status: Voucher["status"];
};

export type VoucherPage = {
  data: Voucher[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
};

export type VoucherListParams = {
  page: number;
  per_page: number;
  status?: "ACTIVE" | "INACTIVE" | "all";
  search?: string;
};

const params = (values: Record<string, string | number | undefined>) => {
  const search = new URLSearchParams();
  Object.entries(values).forEach(([key, value]) => {
    if (value !== undefined && value !== "") search.set(key, String(value));
  });
  return `?${search}`;
};

export const voucherAdminApi = {
  index: async (filters: VoucherListParams, signal?: AbortSignal): Promise<VoucherPage> =>
    (await fetchApi<{ data: VoucherPage }>(`/admin/vouchers${params(filters)}`, { signal })).data,
  store: (payload: VoucherPayload) =>
    fetchApi<{ message: string; data: Voucher }>("/admin/vouchers", { method: "POST", body: JSON.stringify(payload) }),
  update: (id: number, payload: Partial<VoucherPayload>) =>
    fetchApi<{ message: string; data: Voucher }>(`/admin/vouchers/${id}`, { method: "PATCH", body: JSON.stringify(payload) }),
  destroy: (id: number) => fetchApi<{ message: string }>(`/admin/vouchers/${id}`, { method: "DELETE" }),
};

export const voucherAdvisorApi = {
  index: async (signal?: AbortSignal): Promise<AdvisorVoucher[]> =>
    (await fetchApi<{ data: AdvisorVoucher[] }>("/advisor/vouchers", { signal })).data,
};
