import { fetchApi } from "./api";
import { query, type Paged } from "./adminApi";
import type { VoucherSnapshot } from "./voucherService";

type Customer = { id: number; full_name: string; phone: string | null };
type Service = { id: number; name: string };
export type FinishedStatus = "COMPLETED" | "HANDED_OVER";

export type HistoryVehicle = {
  id: number;
  license_plate: string | null;
  vin: string | null;
  brand: string | null;
  model: string | null;
  customer: Customer | null;
  is_deleted: boolean;
};

export type HistoryVehicleRow = HistoryVehicle & { visit_count: number; last_completed_at: string | null };

type Invoice = {
  id: number;
  invoice_code: string;
  total_amount: string;
  status: string;
  voucher_code?: string | null;
  voucher_snapshot?: VoucherSnapshot | null;
};
export type HistoryOrder = {
  id: number;
  repair_order_code: string;
  status: FinishedStatus;
  mileage_received: number | null;
  received_at: string | null;
  completed_at: string | null;
  handed_over_at: string | null;
  invoice: Invoice | null;
};

export type HistoryOrderDetail = HistoryOrder & {
  customer: Customer | null;
  services: Service[];
  work_items: {
    id: number;
    description: string;
    status: string;
    technician: string | null;
    started_at: string | null;
    completed_at: string | null;
  }[];
  assignments: { id: number; status: string; assigned_at: string | null; technician: string | null }[];
  used_parts: { id: number; name: string | null; quantity: number; unit: string | null; unit_price: string; work_item_id: number | null }[];
  invoice: (Invoice & {
    subtotal: string;
    discount_amount: string;
    voucher_code?: string | null;
    voucher_snapshot?: VoucherSnapshot | null;
    items: { id: number; description: string; quantity: number; amount: string }[];
  }) | null;
};

type ListFilters = {
  search?: string;
  date_from?: string;
  date_to?: string;
  service_id?: number;
  status?: FinishedStatus;
  page: number;
};

type ListResult = Paged<HistoryVehicleRow, { vehicles: number; visits: number; visits_this_month: number }> & { services: Service[] };

const base = "/admin/maintenance-history";

export const adminMaintenanceHistoryApi = {
  list: ({ search, ...filters }: ListFilters, signal: AbortSignal) => {
    const params = new URLSearchParams(query(filters));
    if (search) params.set("search", search);
    return fetchApi<ListResult>(base + "?" + params, { signal });
  },
  vehicle: (id: number, page: number, signal: AbortSignal) =>
    fetchApi<Paged<HistoryOrder> & { vehicle: HistoryVehicle }>(base + "/" + id + query({ page }), { signal }),
  order: (vehicleId: number, orderId: number, signal: AbortSignal) =>
    fetchApi<{ data: HistoryOrderDetail }>(base + "/" + vehicleId + "/orders/" + orderId, { signal }),
};

