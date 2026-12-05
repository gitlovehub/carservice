import { fetchApi } from "./api";
import { query } from "./adminApi";

export type StaffingRole = "LEAD" | "ASSISTANT";
export type StaffingStatus = "ASSIGNED" | "IN_PROGRESS" | "COMPLETED" | "CANCELLED" | "REPLACED" | "RELEASED";
export type StaffAssignment = {
  id: number; technician_id: number; technician_name: string | null; role: StaffingRole; status: StaffingStatus;
  planned_start: string; planned_end: string; assigned_at: string; started_at: string | null; ended_at: string | null;
  note?: string | null; overrun?: boolean; next_planned_start?: string | null;
};
export type StaffingWindow = { role: StaffingRole; planned_start: string; planned_end?: string; replace_id?: number };
type Candidate = {
  technician_id: number; name: string | null; level: string | null; experience_years: number | null;
  workload_minutes: number; shift: { start: string | null; end: string | null }; reasons: string[];
};
export type RankedCandidate = Candidate & { score: number; components: { skill: number; workload: number; experience: number } };
type CandidateList = {
  planned_start: string; planned_end: string; warnings: string[]; eligible: RankedCandidate[]; excluded: Candidate[];
};
type StaffingList = {
  data: StaffAssignment[]; legacy_technician: string | null; status: string; can_assign: boolean; standard_minutes: number | null;
};
type StaffingEvent = {
  id: number; actor_id: number | null; event_type: string; occurred_at: string; technician_name: string | null; reason: string | null;
  old_values: Partial<StaffAssignment> | null; new_values: Partial<StaffAssignment> | null;
};
const base = (id: number) => "/work-items/" + id + "/staff-assignments";

function mutation<T>(path: string, method: string, values: object, key: string) {
  return fetchApi<T>(path, { method, body: JSON.stringify(values), headers: { "Idempotency-Key": key } });
}

export const workItemStaffingApi = {
  index: (id: number, signal: AbortSignal) => fetchApi<StaffingList>(base(id), { signal }),
  candidates: (id: number, window: StaffingWindow, signal: AbortSignal) =>
    fetchApi<CandidateList>(base(id) + "/candidates" + query(window), { signal }),
  history: (id: number, page: number, signal: AbortSignal) =>
    fetchApi<{ data: StaffingEvent[]; current_page: number; last_page: number; total: number; per_page: number }>(base(id) + "/history" + query({ page }), { signal }),
  save: (id: number, input: StaffingWindow & { technician_id: number; note?: string }, key: string) =>
    mutation<{ data: StaffAssignment }>(base(id), "POST", input, key),
  cancel: (id: number, assignment: number, reason: string, key: string) =>
    mutation<{ data: StaffAssignment }>(base(id) + "/" + assignment, "DELETE", { reason }, key),
  participate: (id: number, assignment: number, action: "start" | "finish", key: string) =>
    mutation<{ data: StaffAssignment }>(base(id) + "/" + assignment + "/participation", "PATCH", { action }, key),
};
