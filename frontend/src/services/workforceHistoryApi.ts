import { fetchApi } from "./api";
import { type PageMeta } from "./adminApi";

export type WorkforceKind = "vehicles" | "technicians";
export type WorkforceTotals = {
  records: number; vehicles: number; participated_vehicles: number; orders: number; participated_orders: number;
  items: number; participated_items: number; technicians: number; completed_items: number; completed_assignments: number;
  lead_count: number; assistant_count: number; overlaps_count: number; invalid_count: number;
  actual_seconds: number | null; last_participation_at: string | null;
};
export type VehicleIdentity = { id: number; license_plate: string | null; vin?: string | null; brand: string | null;
  model: string | null; customer_name: string | null; is_deleted: boolean };
export type TechnicianIdentity = { id: number; employee_id: number; name: string | null; employee_status: string | null;
  level: string | null; experience_years: number | null; specialties: { id: number; name: string; is_active: boolean }[] };
export type WorkforceVehicle = WorkforceTotals & VehicleIdentity;
export type WorkforceTechnician = WorkforceTotals & TechnicianIdentity;
export type WorkforceRecord = {
  assignment_id: number | null; work_item_id: number; repair_order_id: number; repair_order_code: string; order_customer_name: string | null;
  order_status: string; item_status: string; vehicle_id: number; license_plate: string | null;
  technician_id: number; technician_name: string | null; service_name: string | null; item_description: string | null;
  historical_labels: { technician: boolean; service: boolean; item: boolean };
  source: "SYSTEM" | "LEGACY"; role: "LEAD" | "ASSISTANT" | null; status: string | null;
  planned_start: string | null; planned_end: string | null; assigned_at: string | null;
  started_at: string | null; ended_at: string | null; reference_at: string | null;
  actual_seconds: number | null; overlaps: boolean; invalid_interval: boolean;
};
type WorkforceEvent = {
  id: number; actor_id: number | null; event_type: string; occurred_at: string | null; reason: string | null;
  old_values: { status?: string } | null; new_values: { status?: string } | null;
};
type Option = { id: number; name: string };
type Page<T> = { data: T[]; meta: PageMeta };
const base = "/admin/workforce-history";
const suffix = (params: URLSearchParams) => params.size ? "?" + params : "";

export const workforceHistoryApi = {
  vehicles: (params: URLSearchParams, signal: AbortSignal) =>
    fetchApi<Page<WorkforceVehicle>>(base + "/vehicles" + suffix(params), { signal }),
  technicians: (params: URLSearchParams, signal: AbortSignal) =>
    fetchApi<Page<WorkforceTechnician>>(base + "/technicians" + suffix(params), { signal }),
  detail: (kind: WorkforceKind, id: number, params: URLSearchParams, signal: AbortSignal) =>
    fetchApi<Page<WorkforceRecord> & { entity: VehicleIdentity | TechnicianIdentity; summary: WorkforceTotals }>(
      base + "/" + kind + "/" + id + suffix(params), { signal }),
  summary: (params: URLSearchParams, signal: AbortSignal) =>
    fetchApi<{ data: WorkforceTotals }>(base + "/summary" + suffix(params), { signal }).then(result => result.data),
  options: (signal: AbortSignal) => fetchApi<{ technicians: Option[]; services: Option[] }>(base + "/options", { signal }),
  events: (id: number, page: number, signal: AbortSignal) =>
    fetchApi<Page<WorkforceEvent>>(base + "/assignments/" + id + "/events?page=" + page, { signal }),
};
