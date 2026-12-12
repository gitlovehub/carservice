import { useRef, useState, type ReactNode } from "react";
import { Button, EmptyState, ErrorState, Field, Input, LoadingState, Modal, Select, Switch, Textarea } from "../../components/ui";
import { useAppFeedback } from "../../components/ui/feedbackContext";
import { ApiClientError } from "../../services/api";
import { errorMessage, type StaffLevel } from "../../services/adminApi";
import { adminTechnicianApi, skillLabels, useTechnicianQuery, type ScheduleDay, type ScheduleMode, type ServiceRequirements, type Specialty, type TechnicianProfile } from "../../services/adminTechnicianApi";
import { PaneSection } from "./kit/AdminKit";


function useSaveGate() {
  const active = useRef(false);
  const [saving, setSaving] = useState(false);
  return {
    saving,
    begin: () => {
      if (active.current) return false;
      active.current = true;
      setSaving(true);
      return true;
    },
    end: () => { active.current = false; setSaving(false); },
  };
}

function LevelSelect({ value, inherited, onChange }: { value: StaffLevel | ""; inherited?: boolean; onChange: (value: StaffLevel | "") => void }) {
  return <Select value={value} onChange={event => onChange(event.target.value as StaffLevel | "")}>
    {inherited && <option value="">Dùng cấp độ chung</option>}
    {Object.entries(skillLabels).map(([code, label]) => <option key={code} value={code}>{label}</option>)}
  </Select>;
}

function SpecialtyRows({ catalog, selected, add, remove, children }: {
  catalog: Specialty[]; selected: Specialty[]; add: (item: Specialty) => void;
  remove: (id: number) => void; children: (id: number) => ReactNode;
}) {
  const available = catalog.filter(item => item.is_active && !selected.some(current => current.id === item.id));
  return <div className="space-y-3">
    {selected.length === 0 && <EmptyState compact title="Chưa chọn chuyên môn"/>}
    {selected.map(item => <div key={item.id} className="grid items-end gap-2 rounded-control border border-cs-border p-3 sm:grid-cols-[1fr_1fr_auto]">
      <span className="self-center text-small font-semibold">{item.name}{!item.is_active && <small className="block text-cs-muted">Đã ngừng sử dụng</small>}</span>
      {children(item.id)}
      <Button size="sm" aria-label={"Bỏ " + item.name} onClick={() => remove(item.id)}>Bỏ</Button>
    </div>)}
    <Field label="Thêm chuyên môn"><Select value="" disabled={available.length === 0} onChange={event => {
      const item = available.find(option => option.id === Number(event.target.value));
      if (item) add(item);
    }}>
      <option value="">{available.length ? "Chọn từ danh mục" : "Không còn chuyên môn đang dùng"}</option>
      {available.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
    </Select></Field>
  </div>;
}

export function SpecialtyCatalogModal({ onClose, onSaved }: { onClose: () => void; onSaved: () => void }) {
  const list = useTechnicianQuery("specialty-catalog-editor", adminTechnicianApi.specialties);
  const [draft, setDraft] = useState<{ id: number | null; name: string; is_active: boolean }>({ id: null, name: "", is_active: true });
  const { saving, begin, end } = useSaveGate();
  const [error, setError] = useState("");
  const { notify } = useAppFeedback();
  const save = async () => {
    if (!begin()) return;
    setError("");
    try {
      await adminTechnicianApi.saveSpecialty(draft.id, { name: draft.name.trim(), is_active: draft.is_active });
      setDraft({ id: null, name: "", is_active: true });
      list.reload(); onSaved(); notify("Đã lưu chuyên môn.", "success");
    } catch (reason) { setError(errorMessage(reason)); }
    finally { end(); }
  };

  return <Modal open onClose={onClose} dismissible={!saving} title="Danh mục chuyên môn">
    {list.error ? <ErrorState compact description={list.error} onRetry={list.reload}/> : list.loading ? <LoadingState compact/> :
      <ul className="mb-4 space-y-2">{list.data?.map(item => <li key={item.id} className="flex flex-wrap items-center justify-between gap-2 border-b border-cs-border pb-2">
        <span>{item.name} <small className="text-cs-muted">{item.is_active ? "Đang dùng" : "Đã ngừng"}</small></span>
        <Button size="sm" disabled={saving} onClick={() => { setDraft(item); setError(""); }}>Sửa</Button>
      </li>)}</ul>}
    <fieldset disabled={saving} className="grid gap-3 sm:grid-cols-2">
      <Field label={draft.id === null ? "Tên chuyên môn mới" : "Tên chuyên môn"} required><Input maxLength={100} value={draft.name}
        onChange={event => setDraft({ ...draft, name: event.target.value })}/></Field>
      <Field label="Trạng thái"><Select value={draft.is_active ? "active" : "inactive"} onChange={event => setDraft({ ...draft, is_active: event.target.value === "active" })}>
        <option value="active">Đang dùng</option><option value="inactive">Ngừng sử dụng</option>
      </Select></Field>
    </fieldset>
    {error && <ErrorState compact description={error}/>}
    <div className="mt-4 flex flex-wrap gap-2">
      <Button variant="primary" loading={saving} disabled={!draft.name.trim()} onClick={() => void save()}>Lưu chuyên môn</Button>
      {draft.id !== null && <Button disabled={saving} onClick={() => setDraft({ id: null, name: "", is_active: true })}>Thêm mục khác</Button>}
    </div>
  </Modal>;
}

export function TechnicianProfileModal({ id, onClose, onSaved }: { id: number; onClose: () => void; onSaved: () => void }) {
  const gate = useSaveGate();
  const profile = useTechnicianQuery("technician-profile:" + id, signal => adminTechnicianApi.profile(id, signal));
  const catalog = useTechnicianQuery("specialty-catalog", adminTechnicianApi.specialties);
  const failed = profile.error || catalog.error;
  return <Modal open onClose={onClose} dismissible={!gate.saving} title={profile.data?.name ? "Hồ sơ · " + profile.data.name : "Hồ sơ kỹ thuật viên"}>
    {failed ? <ErrorState description={failed} onRetry={() => { profile.reload(); catalog.reload(); }}/>
      : profile.data && catalog.data ? <ProfileForm profile={profile.data} catalog={catalog.data} onSaved={onSaved} onReload={profile.reload} gate={gate}/> : <LoadingState compact/>}
  </Modal>;
}

function ProfileForm({ profile, catalog, onSaved, onReload, gate }: { profile: TechnicianProfile; catalog: Specialty[]; onSaved: () => void; onReload: () => void; gate: ReturnType<typeof useSaveGate> }) {
  const [draft, setDraft] = useState(profile);
  const { saving, begin, end } = gate;
  const [error, setError] = useState("");
  const [conflict, setConflict] = useState(false);
  const { notify } = useAppFeedback();
  const save = async () => {
    if (!begin()) return;
    setError("");
    try {
      const data = await adminTechnicianApi.saveProfile(profile.employee_id, {
        level: draft.level, experience_years: draft.experience_years,
        is_available: draft.is_available, revision: draft.revision,
        specialties: draft.specialties.map(({ id, level }) => ({ id, level })),
      });
      setDraft(data); onSaved(); notify("Đã lưu hồ sơ kỹ thuật viên.", "success");
    } catch (reason) {
      setConflict(reason instanceof ApiClientError && reason.status === 409);
      setError(errorMessage(reason));
    }
    finally { end(); }
  };

  return <fieldset disabled={saving}>
    <p className="mb-3 text-small text-cs-muted">Tài khoản · {draft.account_status === "ACTIVE" ? "Hoạt động" : "Chưa hoạt động"}. Xem giờ làm trong lịch làm việc.</p>
    <div className="mb-4 flex items-center gap-3">
      <Switch label="Sẵn sàng nhận việc" checked={draft.is_available} onChange={is_available => setDraft({ ...draft, is_available })}/>
      <span className="text-small">Sẵn sàng nhận việc</span>
    </div>
    <PaneSection title="Tay nghề và kinh nghiệm">
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Cấp độ chung"><LevelSelect value={draft.level} onChange={level => { if (level) setDraft({ ...draft, level }); }}/></Field>
        <Field label="Số năm kinh nghiệm" optional><Input type="number" min={0} max={80} step={1} value={draft.experience_years ?? ""}
          onChange={event => setDraft({ ...draft, experience_years: event.target.value === "" ? null : event.target.valueAsNumber })}/></Field>
      </div>
    </PaneSection>
    <PaneSection title="Chuyên môn chuẩn hóa">
      {draft.legacy_specialty && <p className="mb-3 text-small text-cs-muted">Chuyên môn cũ · {draft.legacy_specialty}. Đối chiếu trước khi chọn mục trong danh mục.</p>}
      <SpecialtyRows catalog={catalog} selected={draft.specialties} add={item => setDraft({ ...draft, specialties: [...draft.specialties, { ...item, level: null, effective_level: draft.level }] })}
        remove={id => setDraft({ ...draft, specialties: draft.specialties.filter(item => item.id !== id) })}>
        {id => <Field label="Cấp độ chuyên môn"><LevelSelect inherited value={draft.specialties.find(item => item.id === id)?.level ?? ""}
          onChange={level => setDraft({ ...draft, specialties: draft.specialties.map(item => item.id === id ? { ...item, level: level || null } : item) })}/></Field>}
      </SpecialtyRows>
    </PaneSection>
    {error && <ErrorState compact description={error} onRetry={conflict ? onReload : undefined}/>}
    <Button variant="primary" loading={saving} disabled={conflict} onClick={() => void save()}>Lưu hồ sơ</Button>
  </fieldset>;
}

export function ServiceRequirementsModal({ id, name, onClose }: { id: number; name: string; onClose: () => void }) {
  const gate = useSaveGate();
  const request = useTechnicianQuery("specialty-requirements:" + id, signal => adminTechnicianApi.requirements(id, signal));
  const catalog = useTechnicianQuery("specialty-catalog", adminTechnicianApi.specialties);
  const failed = request.error || catalog.error;
  return <Modal open onClose={onClose} dismissible={!gate.saving} title={"Yêu cầu chuyên môn · " + name}>
    {failed ? <ErrorState description={failed} onRetry={() => { request.reload(); catalog.reload(); }}/>
      : request.data && catalog.data ? <RequirementsForm id={id} initial={request.data} catalog={catalog.data} onClose={onClose} onReload={request.reload} gate={gate}/> : <LoadingState compact/>}
  </Modal>;
}

function RequirementsForm({ id, initial, catalog, onClose, onReload, gate }: { id: number; initial: ServiceRequirements; catalog: Specialty[]; onClose: () => void; onReload: () => void; gate: ReturnType<typeof useSaveGate> }) {
  const [mode, setMode] = useState(initial.configured ? initial.requirements.length ? "required" : "none" : "unset");
  const [items, setItems] = useState(initial.requirements);
  const { saving, begin, end } = gate;
  const [error, setError] = useState("");
  const [conflict, setConflict] = useState(false);
  const { notify } = useAppFeedback();
  const save = async () => {
    if (!begin()) return;
    setError("");
    try {
      await adminTechnicianApi.saveRequirements(id, {
        configured: mode !== "unset", revision: initial.revision,
        requirements: mode === "required" ? items.map(({ id, minimum_level }) => ({ id, minimum_level })) : [],
      });
      notify("Đã lưu yêu cầu chuyên môn.", "success"); onClose();
    } catch (reason) {
      setConflict(reason instanceof ApiClientError && reason.status === 409);
      setError(errorMessage(reason));
    }
    finally { end(); }
  };
  return <fieldset disabled={saving} className="space-y-4">
    <Field label="Yêu cầu chuyên môn"><Select value={mode} onChange={event => setMode(event.target.value)}>
      <option value="unset">Chưa cấu hình</option><option value="none">Không yêu cầu chuyên môn</option><option value="required">Có yêu cầu chuyên môn</option>
    </Select></Field>
    {mode === "required" && <SpecialtyRows catalog={catalog} selected={items}
      add={item => setItems([...items, { ...item, minimum_level: "JUNIOR" }])} remove={id => setItems(items.filter(item => item.id !== id))}>
      {id => <Field label="Cấp độ tối thiểu"><LevelSelect value={items.find(item => item.id === id)?.minimum_level ?? "JUNIOR"}
        onChange={level => { if (level) setItems(items.map(item => item.id === id ? { ...item, minimum_level: level } : item)); }}/></Field>}
    </SpecialtyRows>}
    {error && <ErrorState compact description={error} onRetry={conflict ? onReload : undefined}/>}
    <Button variant="primary" loading={saving} disabled={conflict || (mode === "required" && !items.length)} onClick={() => void save()}>Lưu yêu cầu</Button>
  </fieldset>;
}

const todayInGarage = () => new Intl.DateTimeFormat("sv-SE", { dateStyle: "short", timeZone: "Asia/Ho_Chi_Minh" }).format(new Date());
const shiftDate = (date: string, days: number) => {
  const value = new Date(date + "T00:00:00Z");
  value.setUTCDate(value.getUTCDate() + days);
  return value.toISOString().slice(0, 10);
};
const shortDate = (date: string) => date.split("-").reverse().join("/");

export function TechnicianScheduleModal({ id, name, onClose }: { id: number; name: string; onClose: () => void }) {
  const [from, setFrom] = useState(todayInGarage);
  const [draft, setDraft] = useState<ScheduleDay | null>(null);
  const { saving, begin, end } = useSaveGate();
  const [error, setError] = useState("");
  const [conflict, setConflict] = useState(false);
  const { notify } = useAppFeedback();
  const to = shiftDate(from, 6);
  const request = useTechnicianQuery("technician-schedule:" + id + ":" + from, signal => adminTechnicianApi.schedule(id, from, to, signal));
  const move = (days: number) => { setFrom(shiftDate(from, days)); setDraft(null); setError(""); setConflict(false); };
  const save = async () => {
    if (!draft) return;
    if (!begin()) return;
    setError("");
    try {
      await adminTechnicianApi.saveDay(id, {
        date: draft.date, mode: draft.mode, note: draft.note, revision: draft.revision,
        shift_start: draft.mode === "SHIFT" ? draft.shift_start : null,
        shift_end: draft.mode === "SHIFT" ? draft.shift_end : null,
      });
      setDraft(null); request.reload(); notify("Đã lưu lịch làm việc.", "success");
    } catch (reason) {
      setConflict(reason instanceof ApiClientError && reason.status === 409);
      setError(errorMessage(reason));
    }
    finally { end(); }
  };
  return <Modal open title={"Lịch làm việc · " + name} onClose={onClose} dismissible={!saving}>
    <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
      <Button size="sm" disabled={saving} onClick={() => move(-7)}>7 ngày trước</Button>
      <span className="text-small">{shortDate(from)} – {shortDate(to)}</span>
      <Button size="sm" disabled={saving} onClick={() => move(7)}>7 ngày sau</Button>
    </div>
    {request.error ? <ErrorState description={request.error} onRetry={request.reload}/> : request.loading ? <LoadingState compact/> :
      <ul className="space-y-2">{request.data?.map(day => <li key={day.date} className="flex flex-wrap items-center justify-between gap-2 border-b border-cs-border pb-2">
        <div><b>{shortDate(day.date)}</b>
          <p className="text-small text-cs-muted">{day.garage_holiday ? "Gara nghỉ lễ" : day.garage_start ? "Gara " + day.garage_start + "–" + day.garage_end : "Gara đóng cửa"}
            {" · "}{day.mode === "OFF" ? "KTV nghỉ" : day.effective_start ? "Ca " + day.effective_start + "–" + day.effective_end : "Không có ca"}</p>
          {day.holiday_reason && <p className="text-caption text-cs-muted">{day.holiday_reason}</p>}
        </div>
        <Button size="sm" disabled={saving} onClick={() => { setDraft(day); setError(""); setConflict(false); }}>Sửa ca</Button>
      </li>)}</ul>}
    {draft && <fieldset disabled={saving} className="mt-4 grid gap-3 rounded-control border border-cs-border p-3">
      <Field label={"Lịch ngày " + shortDate(draft.date)}><Select value={draft.mode} onChange={event => setDraft({ ...draft, mode: event.target.value as ScheduleMode })}>
        <option value="DEFAULT">Theo giờ gara</option><option value="SHIFT" disabled={!draft.garage_start}>Ca riêng</option><option value="OFF">Nghỉ</option>
      </Select></Field>
      {draft.mode === "SHIFT" && <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Bắt đầu"><Input type="time" value={draft.shift_start ?? ""} onChange={event => setDraft({ ...draft, shift_start: event.target.value })}/></Field>
        <Field label="Kết thúc"><Input type="time" value={draft.shift_end ?? ""} onChange={event => setDraft({ ...draft, shift_end: event.target.value })}/></Field>
      </div>}
      <Field label="Ghi chú" optional><Textarea value={draft.note ?? ""} maxLength={255} onChange={event => setDraft({ ...draft, note: event.target.value })}/></Field>
      {error && <ErrorState compact description={error} onRetry={conflict ? () => { setDraft(null); setConflict(false); setError(""); request.reload(); } : undefined}/>}
      <div className="flex flex-wrap gap-2"><Button disabled={saving} onClick={() => setDraft(null)}>Hủy</Button>
        <Button variant="primary" loading={saving} disabled={conflict} onClick={() => void save()}>Lưu ngày</Button></div>
    </fieldset>}
  </Modal>;
}
