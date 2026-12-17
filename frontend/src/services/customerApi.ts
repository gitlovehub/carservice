import { fetchApi } from "./api";
import type { VoucherSnapshot } from "./voucherService";
import { statusLabels } from "../config/status";

/* ---------- Kiểu dữ liệu theo API_Documentation & backend thực tế ---------- */

export type VehicleBrand = { id?: number; name?: string } | null;

export type CustomerVehicle = {
  id: number;
  license_plate: string | null;
  variant?: string | null;
  year?: number | null;
  mileage?: number | null;
  model_id?: number;
  trim_id?: number | null;
  model?: { id?: number; name?: string; brand?: VehicleBrand } | null;
  trim?: { id: number; name: string; status?: string } | null;
  created_at?: string | null;
  vin?: string | null;
  note?: string | null;
  /** Ảnh đại diện xe (tùy chọn, do gara quản lý); khách chỉ xem. */
  avatar_url?: string | null;
  /** Số phiếu sửa chữa của xe; > 0 → đã có lịch sử, không đổi được hãng/dòng/phiên bản/năm. */
  repair_orders_count?: number;
};

export type AppointmentStatus =
  | "PENDING"
  | "CONFIRMED"
  | "CHECKED_IN"
  | "CANCELLED"
  | "NO_SHOW";

export type CustomerAppointment = {
  id: number;
  appointment_code: string;
  vehicle_id: number;
  appointment_date: string;
  appointment_time: string;
  request_type: string;
  symptom_description?: string | null;
  note?: string | null;
  status: AppointmentStatus | string;
  cancel_reason?: string | null;
  vehicle?: CustomerVehicle | null;
  services?: { id: number; name: string; base_price?: string | number; estimated_minutes?: number }[];
  packages?: { id: number; name: string; mileage_milestone?: number }[];
  /** Chỉ có ở chi tiết: khách còn tự đổi lịch được không (tối đa N lần, trước giờ hẹn ≥ H giờ). */
  reschedule?: { limit: number; cutoff_hours: number; used: number; left: number; deadline: string; allowed: boolean; message: string | null };
};

export type Pagination = {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
};

export type RepairOrderStatus =
  | "RECEIVED"
  | "INSPECTING"
  | "QUOTING"
  | "REVIEW_TEST"
  | "WAITING_APPROVAL"
  | "WAITING_FOR_PARTS"
  | "IN_PROGRESS"
  | "COMPLETED"
  | "HANDED_OVER"
  | "CLOSED";

export type InvoiceItem = {
  id: number;
  item_type?: string;
  description?: string | null;
  quantity: number | string;
  unit_price: number | string;
  amount: number | string;
};

export type QuotationItem = {
  id: number;
  item_type?: "SERVICE" | "PART" | string;
  description?: string | null;
  quantity: number | string;
  unit_price: number | string;
  amount: number | string;
  is_approved?: boolean | null;
  /** Hạng mục bắt buộc: từ chối = từ chối toàn bộ báo giá (PO 19/11). */
  is_required?: boolean;
  required_reason?: string | null;
};

export type CustomerQuotation = {
  id: number;
  repair_order_id: number;
  quotation_code: string;
  /** P3: SUPPLEMENT = phát sinh khi đang sửa (cộng thêm, không thay thế báo giá gốc). */
  type?: "INITIAL" | "SUPPLEMENT";
  reason?: string | null;
  /** Gara báo trước xe phải lưu xưởng qua đêm (không tính phí). */
  stays_overnight?: boolean;
  version: number;
  subtotal: number | string;
  discount_amount: number | string;
  total_amount: number | string;
  voucher_id?: number | null;
  voucher_code?: string | null;
  voucher_snapshot?: VoucherSnapshot | null;
  approved_subtotal?: number | string;
  approved_discount?: number | string;
  approved_net?: number | string;
  status: "DRAFT" | "SENT" | "APPROVED" | "PARTIALLY_APPROVED" | "REJECTED" | "CANCELLED" | string;
  valid_until?: string | null;
  customer_response_at?: string | null;
  items?: QuotationItem[];
};

export type CustomerWorkItem = {
  id: number; description?: string | null; status?: string; started_at?: string | null; completed_at?: string | null;
  service?: { id: number; name?: string; status?: string } | null;
  technician?: { id: number; employee?: { id: number; full_name: string } | null } | null;
};

export type CustomerRepairOrder = {
  id: number;
  /** Biên bản giao nhận đã gửi khách (P2). */
  handovers?: import("./workflowService").WorkflowHandover[];
  /** Phụ tùng đang chờ (P6). */
  part_requests?: Array<{ id: number; quantity: number; status: "REQUESTED" | "ORDERED" | "RECEIVED" | "CANCELLED"; eta_date?: string | null; part?: { name?: string; unit?: string | null } | null }>;
  /** Giờ dự kiến xong (P5) theo phút chuẩn. */
  estimated_ready_at?: string | null;
  /** Kết quả chẩn đoán (P3) — chỉ cột công khai. */
  inspections?: Array<{
    id: number; condition_description?: string | null; diagnosis?: string | null; inspected_at?: string | null;
    items?: Array<{ id: number; item_name: string; condition_status?: string | null; condition_description?: string | null }>;
    recommendations?: Array<{ id: number; item_type: "SERVICE" | "PART"; quantity?: number | null; service?: { name?: string } | null; part?: { name?: string } | null }>;
  }>;
  repair_order_code: string;
  vehicle_id: number;
  mileage_received?: number | null;
  status: RepairOrderStatus | string;
  received_at?: string | null;
  completed_at?: string | null;
  handed_over_at?: string | null;
  vehicle?: CustomerVehicle | null;
  statusHistory?: { id: number; status: string; note?: string | null; created_at?: string | null }[];
  status_history?: { id: number; status: string; note?: string | null; created_at?: string | null }[];
  work_items?: CustomerWorkItem[];
  workItems?: CustomerWorkItem[];
  quotations?: CustomerQuotation[];
  /** Màn chi tiết lịch sử dịch vụ: chỉ tên người phụ trách (không có SĐT/tài khoản nhân viên). */
  advisor?: { id: number; full_name: string } | null;
  used_parts?: Array<{ id: number; work_item_id?: number | null; quantity: number | string; unit_price: number | string; used_at?: string | null; part?: { id: number; name: string; unit?: string | null } | null }>;
  appointment?: {
    id: number; appointment_code?: string; request_type?: string; symptom_description?: string | null;
    services?: { id: number; name: string }[]; packages?: { id: number; name: string }[];
  } | null;
  initial_condition?: string | null;
  /** Lời khách kể / yêu cầu thêm tại quầy. */
  customer_request?: string | null;
  invoice?: {
    id: number;
    invoice_code: string;
    total_amount: number | string;
    subtotal?: number | string;
    discount_amount?: number | string;
    voucher_id?: number | null;
    voucher_code?: string | null;
    voucher_snapshot?: VoucherSnapshot | null;
    status: "UNPAID" | "PARTIALLY_PAID" | "PAID" | "CANCELLED" | string;
    created_at?: string | null;
    items?: InvoiceItem[];
    payments?: { id: number; amount: number | string; status: string; payment_date?: string; paid_at?: string | null; created_at?: string | null; payment_method?: string }[];
  } | null;
};

/* ---------- Gọi API ---------- */

export async function getMyVehicles(): Promise<CustomerVehicle[]> {
  const res = await fetchApi("/me/vehicles");
  return Array.isArray(res?.data) ? res.data : [];
}

export async function addMyVehicle(data: {
  model_id?: number;
  trim_id?: number | null;
  model_name?: string;
  license_plate?: string | null;
  mileage?: number;
  year?: number;
}) {
  return fetchApi("/me/vehicles", {
    method: "POST",
    body: JSON.stringify(data),
  });
}

export async function updateMyVehicle(
  id: number,
  data: {
    model_id?: number;
    trim_id?: number | null;
    license_plate?: string | null;
    mileage?: number;
    year?: number;
    note?: string;
  },
) {
  return fetchApi(`/me/vehicles/${id}`, {
    method: "PATCH",
    body: JSON.stringify(data),
  });
}

export async function deleteMyVehicle(id: number) {
  return fetchApi(`/me/vehicles/${id}`, {
    method: "DELETE",
  });
}

export async function updateMyVehicleMileage(id: number, mileage: number) {
  return updateMyVehicle(id, { mileage });
}

export async function getMyAppointments(params: {
  status?: string;
  page?: number;
  perPage?: number;
} = {}): Promise<{ items: CustomerAppointment[]; pagination: Pagination }> {
  const query = new URLSearchParams();
  if (params.status) query.set("status", params.status);
  query.set("page", String(params.page ?? 1));
  query.set("per_page", String(params.perPage ?? 10));

  const res = await fetchApi(`/appointments?${query.toString()}`);
  return {
    items: Array.isArray(res?.data) ? res.data : [],
    pagination: res?.pagination ?? {
      current_page: 1,
      per_page: params.perPage ?? 10,
      total: Array.isArray(res?.data) ? res.data.length : 0,
      last_page: 1,
    },
  };
}

export async function getAppointmentDetail(id: number): Promise<CustomerAppointment> {
  const res = await fetchApi(`/appointments/${id}`);
  return res.data;
}

export async function updateAppointment(
  id: number,
  data: { appointment_date?: string; appointment_time?: string; note?: string },
) {
  return fetchApi(`/appointments/${id}`, {
    method: "PATCH",
    body: JSON.stringify(data),
  });
}

export async function cancelAppointment(id: number, cancelReason: string) {
  return fetchApi(`/appointments/${id}/cancel`, {
    method: "POST",
    body: JSON.stringify({ cancel_reason: cancelReason }),
  });
}

export async function getMyRepairOrders(): Promise<CustomerRepairOrder[]> {
  const res = await fetchApi("/me/repair-orders");
  return Array.isArray(res?.data) ? res.data : [];
}

/** Phiếu kèm báo giá đã gửi + hóa đơn + thanh toán — MỘT request cho trang Báo giá / Hóa đơn / Thanh toán. */
export async function getMyBillingOrders(): Promise<CustomerRepairOrder[]> {
  const res = await fetchApi("/me/repair-orders?include=billing&per_page=100");
  return Array.isArray(res?.data) ? res.data : [];
}

export async function getMyRepairOrderDetail(id: number): Promise<CustomerRepairOrder> {
  return fetchApi(`/me/repair-orders/${id}`);
}

export async function respondQuotation(
  quotationId: number,
  responses: { item_id: number; is_approved: boolean }[],
) {
  return fetchApi(`/me/quotations/${quotationId}/respond`, {
    method: "POST",
    body: JSON.stringify({ responses }),
  });
}

export type CustomerReview = {
  id: number;
  repair_order_id: number;
  customer_id: number;
  overall_rating: number;
  advisor_rating?: number | null;
  technician_rating?: number | null;
  comment?: string | null;
  reply?: string | null;
  replied_at?: string | null;
  reply_edited_at?: string | null;
  created_at?: string | null;
  repair_order?: CustomerRepairOrder | null;
  repairOrder?: CustomerRepairOrder | null;
};

export async function getMyReviews(): Promise<CustomerReview[]> {
  const res = await fetchApi("/me/reviews");
  return Array.isArray(res?.data) ? res.data : [];
}

export async function submitReview(data: {
  repair_order_id: number;
  overall_rating: number;
  comment?: string;
}) {
  return fetchApi("/me/reviews", {
    method: "POST",
    body: JSON.stringify(data),
  });
}

/* ---------- Hiển thị ---------- */

// Nhãn trạng thái lấy từ nguồn chung config/status.ts (góc nhìn khách hàng) — không khai báo lại ở đây.
export const quotationStatusLabel = statusLabels("quotation", "customer");
export const invoiceStatusLabel = statusLabels("invoice", "customer");
/** CREATED là mã cũ cùng nghĩa PENDING — bỏ khỏi danh sách để bộ lọc không lặp "Chờ xác nhận". */
export const appointmentStatusLabel = Object.fromEntries(
  Object.entries(statusLabels("appointment", "customer")).filter(([code]) => code !== "CREATED"),
);

export const requestTypeLabel: Record<string, string> = {
  DIAGNOSIS: "Kiểm tra / chẩn đoán",
  REPAIR: "Sửa chữa",
  MAINTENANCE: "Bảo dưỡng",
  REPLACEMENT: "Thay thế phụ tùng",
};

export const repairStatusLabel = statusLabels("repair", "customer");

export const FINISHED_REPAIR_STATUSES = ["COMPLETED", "HANDED_OVER", "CLOSED"];

export function getVehicleName(vehicle?: CustomerVehicle | null): string {
  if (!vehicle) return "Xe chưa xác định";
  return (
    [vehicle.model?.brand?.name, vehicle.model?.name, vehicle.trim?.name || vehicle.variant]
      .filter(Boolean)
      .join(" ") || "Xe của bạn"
  );
}

export function formatMoney(value: number | string | null | undefined): string {
  const n = Number(value ?? 0);
  return `${(Number.isFinite(n) ? n : 0).toLocaleString("vi-VN")} đ`;
}

/*
 * Định dạng ngày giờ DÙNG CHUNG cho toàn web khách — luôn 24 giờ, không hiện giây, ngày có số 0 đầu:
 *   ngày: 09/11/2026 · giờ: 07:05 · ngày giờ: 07:05 - 09/11/2026
 * (hourCycle h23 để 0 giờ là "00", không phụ thuộc cài đặt 12/24 giờ của máy.)
 */
const DATE_FMT = new Intl.DateTimeFormat("vi-VN", { day: "2-digit", month: "2-digit", year: "numeric" });
const TIME_FMT = new Intl.DateTimeFormat("vi-VN", { hour: "2-digit", minute: "2-digit", hourCycle: "h23" });
const toDate = (value?: string | Date | null) => {
  if (!value) return null;
  const d = value instanceof Date ? value : new Date(value);
  return Number.isNaN(d.getTime()) ? null : d;
};

/** "09/11/2026"; trống/sai → "—". */
export function formatDate(value?: string | Date | null): string {
  const d = toDate(value);
  return d ? DATE_FMT.format(d) : typeof value === "string" && value ? value : "—";
}

/** Giờ 24h "HH:mm": nhận "09:00:00" (cột TIME) hoặc ngày giờ đầy đủ. */
export function formatTime(value?: string | Date | null): string {
  if (!value) return "—";
  if (typeof value === "string" && /^\d{1,2}:\d{2}/.test(value)) return value.slice(0, 5).padStart(5, "0");
  const d = toDate(value);
  return d ? TIME_FMT.format(d) : "—";
}

/** "07:05 - 09/11/2026"; trống/sai → "—". */
export function formatDateTime(value?: string | Date | null): string {
  const d = toDate(value);
  return d ? `${TIME_FMT.format(d)} - ${DATE_FMT.format(d)}` : "—";
}
export type AdvisorCustomer = {
  id: number;
  full_name: string;
  phone: string;
  email: string | null;
  address: string | null;
};

export type AdvisorCustomerInput = {
  full_name: string;
  phone: string;
  email?: string | null;
  address?: string | null;
};

export type AdvisorCustomerPage = {
  data: AdvisorCustomer[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
};

export async function getAdvisorCustomers(params: {
  search?: string;
  page?: number;
} = {}): Promise<AdvisorCustomerPage> {
  const query = new URLSearchParams();
  const search = params.search?.trim();

  if (search) {
    query.set("search", search);
  }

  query.set("page", String(params.page ?? 1));

  const res = await fetchApi(`/customers?${query.toString()}`);
  const result = res?.data;

  return {
    data: Array.isArray(result?.data) ? result.data : [],
    current_page: result?.current_page ?? 1,
    last_page: result?.last_page ?? 1,
    per_page: result?.per_page ?? 10,
    total: result?.total ?? 0,
  };
}

export async function createAdvisorCustomer(
  data: AdvisorCustomerInput,
): Promise<AdvisorCustomer> {
  const res = await fetchApi("/customers", {
    method: "POST",
    body: JSON.stringify(data),
  });

  return res.data;
}

export async function updateAdvisorCustomer(
  id: number,
  data: Partial<AdvisorCustomerInput>,
): Promise<AdvisorCustomer> {
  const res = await fetchApi(`/customers/${id}`, {
    method: "PATCH",
    body: JSON.stringify(data),
  });

  return res.data;
}

export async function getAdvisorCustomerDetail(
  id: number,
): Promise<AdvisorCustomer> {
  const res = await fetchApi(`/customers/${id}`);

  return res.data;
}


/* ---------- Thanh toán VNPay ---------- */

export type VnpayCreateResponse = {
  payment_id: number;
  txn_ref: string;
  amount: number | string;
  status: string;
  expires_at: string | null;
  payment_url: string;
};

export type VnpayPaymentResult = "PENDING" | "SUCCESS" | "FAILED" | "CANCELLED";

export type VnpayReturnResponse = {
  result: VnpayPaymentResult;
  message: string;
  /** Khách trả từ email: link mở lại hoá đơn khi giao dịch lỗi / huỷ (do Backend cấp). */
  retry_url?: string | null;
  vnp_response_code: string;
  payment: {
    id: number;
    txn_ref: string;
    amount: number | string;
    status: VnpayPaymentResult;
    transaction_code: string | null;
    bank_code: string | null;
    paid_at: string | null;
    expires_at: string | null;
  };
  invoice: {
    id: number;
    invoice_code: string;
    repair_order_id: number;
    total_amount: number | string;
    status: string;
  };
};

/** Backend tự tính số tiền còn phải trả; Frontend chỉ gửi mã hóa đơn. */
export async function createVnpayPayment(invoiceId: number): Promise<VnpayCreateResponse> {
  const idempotencyKey = typeof crypto !== "undefined" && "randomUUID" in crypto
    ? crypto.randomUUID()
    : `${Date.now()}-${Math.random().toString(36).slice(2)}`;

  return fetchApi<VnpayCreateResponse>(`/me/invoices/${invoiceId}/vnpay`, {
    method: "POST",
    headers: { "Idempotency-Key": idempotencyKey },
  });
}

/** Chuyển nguyên query string VNPay trả về cho Backend xác thực chữ ký và đọc trạng thái từ Database. */
export async function getVnpayReturnResult(search: string): Promise<VnpayReturnResponse> {
  const query = search.startsWith("?") ? search.slice(1) : search;
  return fetchApi<VnpayReturnResponse>(`/payments/vnpay/return?${query}`);
}

export const paymentMethodLabel: Record<string, string> = {
  DIRECT: "Tiền mặt tại quầy",
  QR: "Chuyển khoản QR",
  TRANSFER: "Chuyển khoản tại quầy",
  CARD: "Thẻ ngân hàng",
  EWALLET: "Ví điện tử",
  VNPAY: "VNPay",
};

export const paymentStatusLabel = statusLabels("payment", "customer");