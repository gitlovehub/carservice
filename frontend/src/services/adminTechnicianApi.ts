import { useEffect, useEffectEvent, useState } from "react";
import { fetchApi } from "./api";
import { errorMessage, query, type StaffLevel } from "./adminApi";
import { LIVE_EVENT } from "./liveSync";

export type Specialty = { id: number; name: string; is_active: boolean };
export type TechnicianProfile = {
  employee_id: number; name: string; level: StaffLevel; experience_years: number | null; legacy_specialty: string | null;
  account_status: string | null; employee_status: string; is_available: boolean; revision: string;
  specialties: Array<Specialty & { level: StaffLevel | null; effective_level: StaffLevel }>;
};
export type ServiceRequirements = {
  configured: boolean;
  revision: string;
  requirements: Array<Specialty & { minimum_level: StaffLevel }>;
};
export type ScheduleMode = "DEFAULT" | "SHIFT" | "OFF";
export type ScheduleDay = {
  date: string; garage_start: string | null; garage_end: string | null; garage_holiday: boolean;
  holiday_reason: string | null; mode: ScheduleMode; shift_start: string | null; shift_end: string | null;
  effective_start: string | null; effective_end: string | null; note: string | null; revision: string;
};
export const skillLabels: Record<StaffLevel, string> = { JUNIOR: "Cơ bản", SENIOR: "Thành thạo", EXPERT: "Chuyên gia" };

function save<T>(path: string, method: "POST" | "PATCH" | "PUT", body: object) {
  return fetchApi<{ data: T }>(path, { method, body: JSON.stringify(body) }).then(result => result.data);
}

/** Keep editor snapshots stable until an explicit reload and ignore retired requests. */
export function useTechnicianQuery<T>(key: string, load: (signal: AbortSignal) => Promise<T>, refreshOnLive = false) {
  const request = useEffectEvent(load);
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState<{ key: string; attempt: number; data: T | null; error: string } | null>(null);

  useEffect(() => {
    let active: AbortController | undefined;
    const refresh = () => {
      active?.abort();
      const controller = new AbortController();
      active = controller;
      void request(controller.signal).then(data => {
        if (!controller.signal.aborted) setResult({ key, attempt, data, error: "" });
      }).catch((error: unknown) => {
        if (!controller.signal.aborted) setResult({ key, attempt, data: null, error: errorMessage(error) });
      });
    };
    refresh();
    const onLive = () => {
      if (document.visibilityState === "visible") refresh();
    };
    if (refreshOnLive) window.addEventListener(LIVE_EVENT, onLive);
    return () => {
      active?.abort();
      window.removeEventListener(LIVE_EVENT, onLive);
    };
  }, [key, attempt, refreshOnLive]);

  const current = result?.key === key && result.attempt === attempt ? result : null;
  return {
    data: current?.data ?? null,
    error: current?.error ?? "",
    loading: current === null,
    reload: () => setAttempt(value => value + 1),
  };
}

const profilePath = (id: number) => "/admin/staff/" + id + "/technician-profile";
const schedulePath = (id: number) => "/admin/staff/" + id + "/schedule";
const servicePath = (id: number) => "/admin/services/" + id + "/specialty-requirements";

export const adminTechnicianApi = {
  specialties: (signal: AbortSignal) => fetchApi<{ data: Specialty[] }>("/admin/specialties", { signal }).then(result => result.data),
  saveSpecialty: (id: number | null, body: Pick<Specialty, "name" | "is_active">) =>
    save<Specialty>(id === null ? "/admin/specialties" : "/admin/specialties/" + id, id === null ? "POST" : "PATCH", body),
  profile: (id: number, signal: AbortSignal) => fetchApi<{ data: TechnicianProfile }>(profilePath(id), { signal }).then(result => result.data),
  saveProfile: (id: number, body: Pick<TechnicianProfile, "level" | "experience_years" | "is_available" | "revision"> & { specialties: Array<{ id: number; level: StaffLevel | null }> }) =>
    save<TechnicianProfile>(profilePath(id), "PUT", body),
  schedule: (id: number, from: string, to: string, signal: AbortSignal) =>
    fetchApi<{ data: ScheduleDay[] }>(schedulePath(id) + query({ from, to }), { signal }).then(result => result.data),
  saveDay: (id: number, body: Pick<ScheduleDay, "date" | "mode" | "shift_start" | "shift_end" | "note" | "revision">) => save<ScheduleDay>(schedulePath(id), "PUT", body),
  requirements: (id: number, signal: AbortSignal) => fetchApi<{ data: ServiceRequirements }>(servicePath(id), { signal }).then(result => result.data),
  saveRequirements: (id: number, body: { configured: boolean; revision: string; requirements: Array<{ id: number; minimum_level: StaffLevel }> }) =>
    save<ServiceRequirements>(servicePath(id), "PUT", body),
};
