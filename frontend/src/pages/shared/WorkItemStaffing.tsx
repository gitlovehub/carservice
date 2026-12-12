import { useEffect, useEffectEvent, useRef, useState } from "react";
import { Button, EmptyState, ErrorState, Field, Input, LoadingState, Modal, Pagination, Select, Textarea } from "../../components/ui";
import { useAppFeedback } from "../../components/ui/feedbackContext";
import { errorMessage } from "../../services/adminApi";
import { useTechnicianQuery } from "../../services/adminTechnicianApi";
import { workItemStaffingApi, type StaffAssignment, type StaffingRole, type StaffingWindow } from "../../services/workItemStaffingApi";

const dateTime = new Intl.DateTimeFormat("vi-VN", { timeZone: "Asia/Ho_Chi_Minh", dateStyle: "short", timeStyle: "short" });
const display = (value: string | null) => value ? dateTime.format(new Date(value)) : "—";
const roleLabels: Record<StaffingRole, string> = { LEAD: "Thợ chính", ASSISTANT: "Thợ hỗ trợ" };
const eventLabels: Record<string, string> = { ASSIGNED: "Phân công", STARTED: "Bắt đầu", COMPLETED: "Hoàn thành", RELEASED: "Giải phóng ca", CANCELLED: "Hủy", REPLACED: "Đổi người hoặc ca" };

export function WorkItemStaffingButton({ id, status, onChanged }: { id: number; status: string; onChanged?: () => void }) {
  const [open, setOpen] = useState(false);
  const changed = useRef(false);
  return <>
    <Button size="sm" icon="users" onClick={() => setOpen(true)}>{["PENDING", "IN_PROGRESS"].includes(status) ? "Phân công" : "Xem phân công"}</Button>
    {open && <StaffingModal id={id} onChanged={() => { changed.current = true; }} onClose={() => {
      setOpen(false);
      if (changed.current) { changed.current = false; onChanged?.(); }
    }}/>}
  </>;
}

type Edit = { role: StaffingRole; replace?: StaffAssignment };
type Mode = "current" | "history";

function StaffingModal({ id, onClose, onChanged }: { id: number; onClose: () => void; onChanged?: () => void }) {
  const [mode, setMode] = useState<Mode>("current");
  const [editor, setEditor] = useState<Edit | null>(null);
  const [cancelRow, setCancelRow] = useState<StaffAssignment | null>(null);
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const gate = useRef(false);
  const lastRequest = useRef<{ signature: string; key: string } | null>(null);
  const list = useTechnicianQuery("work-staffing:" + id, signal => workItemStaffingApi.index(id, signal), true);
  const { notify } = useAppFeedback();
  const refresh = useEffectEvent(() => { if (!gate.current && !editor && !cancelRow && mode === "current") list.reload(); });
  useEffect(() => {
    const timer = window.setInterval(() => refresh(), 30000);
    return () => window.clearInterval(timer);
  }, []);

  const act = async (signature: string, request: (key: string) => Promise<unknown>) => {
    if (gate.current) return;
    gate.current = true;
    setBusy(true);
    setError("");
    if (lastRequest.current?.signature !== signature) lastRequest.current = { signature, key: crypto.randomUUID() };
    try {
      await request(lastRequest.current.key);
      lastRequest.current = null;
      setCancelRow(null);
      setEditor(null);
      setReason("");
      list.reload();
      onChanged?.();
      notify("Đã cập nhật phân công.", "success");
    } catch (issue) {
      setError(errorMessage(issue));
    } finally {
      gate.current = false;
      setBusy(false);
    }
  };
  const changeView = (next: Mode) => { setMode(next); setEditor(null); setCancelRow(null); setError(""); };
  const edit = (next: Edit | null) => { setEditor(next); setCancelRow(null); setError(""); };

  return <Modal open dismissible={!busy} onClose={onClose} title="Phân công hạng mục" className="max-w-3xl">
    <div className="mb-4 flex flex-wrap gap-2">
      <Button size="sm" variant={mode === "current" ? "primary" : "secondary"} disabled={busy} onClick={() => changeView("current")}>Hiện tại</Button>
      <Button size="sm" variant={mode === "history" ? "primary" : "secondary"} disabled={busy} onClick={() => changeView("history")}>Lịch sử thay đổi</Button>
    </div>
    {mode === "history" ? <History id={id}/> : <>
      {list.error ? <ErrorState compact description={list.error} onRetry={list.reload}/> : list.loading ? <LoadingState compact/>
        : list.data && <>
          {list.data.legacy_technician && <p className="mb-3 text-small text-cs-muted">KTV trên dữ liệu cũ · {list.data.legacy_technician}. Chưa có sự kiện phân công cấp hạng mục.</p>}
          {list.data.data.length === 0 && <EmptyState compact title="Chưa có phân công đang hiệu lực"/>}
          <ul className="space-y-3">
            {list.data.data.map(row => <li key={row.id} className="rounded-control border border-cs-border p-3">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div><b>{row.technician_name ?? "KTV #" + row.technician_id}</b> · {roleLabels[row.role]}
                  <p className="text-small text-cs-muted">{display(row.planned_start)} → {display(row.planned_end)} · {row.status === "IN_PROGRESS" ? "Đang làm" : "Đã phân công"}</p>
                </div>
                {list.data?.can_assign && <div className="flex flex-wrap gap-2">
                  <Button size="sm" disabled={busy} onClick={() => edit({ role: row.role, replace: row })}>Đổi người hoặc ca</Button>
                  <Button size="sm" disabled={busy} onClick={() => { setEditor(null); setCancelRow(row); setReason(""); setError(""); }}>Hủy phân công</Button>
                  {list.data.status === "IN_PROGRESS" && row.status === "ASSIGNED" && <Button size="sm" disabled={busy}
                    onClick={() => void act("start:" + row.id, key => workItemStaffingApi.participate(id, row.id, "start", key))}>Ghi bắt đầu</Button>}
                  {list.data.status === "IN_PROGRESS" && row.status === "IN_PROGRESS" && row.role === "ASSISTANT" && <Button size="sm" disabled={busy}
                    onClick={() => void act("finish:" + row.id, key => workItemStaffingApi.participate(id, row.id, "finish", key))}>Ghi kết thúc</Button>}
                </div>}
              </div>
              {row.note && <p className="text-small text-cs-muted">{row.note}</p>}
              {row.overrun && <p className="mt-2 text-small text-warning-fg" role="status">Đã quá giờ dự kiến. {row.next_planned_start ? "Ca kế tiếp có thể bị ảnh hưởng: " + display(row.next_planned_start) : "Thời gian làm thực tế chưa kết thúc."}</p>}
            </li>)}
          </ul>
          {list.data.can_assign && !editor && !cancelRow && <div className="mt-3 flex flex-wrap gap-2">
            {list.data.data.some(row => row.role === "LEAD")
              ? <Button disabled={busy} onClick={() => edit({ role: "ASSISTANT" })}>Thêm thợ hỗ trợ</Button>
              : <Button variant="primary" disabled={busy} onClick={() => edit({ role: "LEAD" })}>Chọn thợ chính</Button>}
          </div>}
          {editor && list.data.can_assign && <AssignmentForm key={editor.replace?.id ?? editor.role}
            id={id} edit={editor} standardMinutes={list.data.standard_minutes} busy={busy} onCancel={() => edit(null)}
            onSave={input => act("save:" + JSON.stringify(input), key => workItemStaffingApi.save(id, input, key))}/>}
          {cancelRow && <fieldset disabled={busy} className="mt-4 space-y-3 rounded-control border border-cs-border p-3">
            <Field label={"Lý do hủy · " + (cancelRow.technician_name ?? roleLabels[cancelRow.role])} required>
              <Textarea value={reason} maxLength={500} onChange={event => setReason(event.target.value)}/>
            </Field>
            <div className="flex flex-wrap gap-2">
              <Button onClick={() => setCancelRow(null)}>Quay lại</Button>
              <Button variant="primary" loading={busy} disabled={!reason.trim()}
                onClick={() => void act("cancel:" + cancelRow.id + ":" + reason.trim(), key => workItemStaffingApi.cancel(id, cancelRow.id, reason.trim(), key))}>Xác nhận hủy</Button>
            </div>
          </fieldset>}
        </>}
      {error && <ErrorState compact description={error} onRetry={list.reload}/>}
    </>}
  </Modal>;
}

const garageDateTime = new Intl.DateTimeFormat("sv-SE", { timeZone: "Asia/Ho_Chi_Minh", dateStyle: "short", timeStyle: "short" });
const inputTime = (value?: string) => value ? garageDateTime.format(new Date(value)).replace(" ", "T") : "";

function AssignmentForm({ id, edit, standardMinutes, busy, onSave, onCancel }: {
  id: number; edit: Edit; standardMinutes: number | null; busy: boolean;
  onSave: (input: StaffingWindow & { technician_id: number; note?: string }) => Promise<void>; onCancel: () => void;
}) {
  const [start, setStart] = useState(() => inputTime(edit.replace?.planned_start));
  const [end, setEnd] = useState(() => inputTime(edit.replace?.planned_end));
  const [note, setNote] = useState("");
  const [selected, setSelected] = useState("");
  const [window, setWindow] = useState<StaffingWindow | null>(null);
  const [version, setVersion] = useState(0);
  const clear = () => { setWindow(null); setSelected(""); };
  return <fieldset disabled={busy} className="mt-4 space-y-3 rounded-control border border-cs-border p-3">
    <legend className="px-1 font-semibold">{edit.replace ? "Đổi người hoặc ca · " : ""}{roleLabels[edit.role]}</legend>
    <div className="grid gap-3 sm:grid-cols-2">
      <Field label="Bắt đầu dự kiến (giờ gara)" required><Input type="datetime-local" value={start} onChange={event => { setStart(event.target.value); clear(); }}/></Field>
      <Field label="Kết thúc dự kiến" required={!standardMinutes}
        hint={standardMinutes ? "Có thể để trống để dùng " + standardMinutes + " phút chuẩn của hạng mục." : "Cần nhập giờ kết thúc vì hạng mục chưa có thời lượng."}>
        <Input type="datetime-local" value={end} onChange={event => { setEnd(event.target.value); clear(); }}/>
        {end && <Button size="sm" onClick={() => { setEnd(""); clear(); }}>Xóa giờ kết thúc</Button>}
      </Field>
    </div>
    <Button disabled={!start.includes("T") || (!end && !standardMinutes) || (!!end && end <= start)}
      onClick={() => { setSelected(""); setVersion(value => value + 1); setWindow({ role: edit.role, planned_start: start, planned_end: end || undefined, replace_id: edit.replace?.id }); }}>Tìm kỹ thuật viên</Button>
    {window && <Candidates key={version} id={id} window={window} selected={selected} onSelect={setSelected}/>}
    <Field label={edit.replace ? "Lý do thay đổi" : "Ghi chú"} required={!!edit.replace}>
      <Textarea value={note} maxLength={500} onChange={event => setNote(event.target.value)}/>
    </Field>
    <div className="flex flex-wrap gap-2">
      <Button onClick={onCancel}>Quay lại</Button>
      <Button variant="primary" loading={busy} disabled={!window || !selected || (!!edit.replace && !note.trim())}
        onClick={() => { if (window) void onSave({ ...window, technician_id: Number(selected), note: note.trim() || undefined }); }}>Lưu phân công</Button>
    </div>
  </fieldset>;
}

function Candidates({ id, window, selected, onSelect }: { id: number; window: StaffingWindow; selected: string; onSelect: (value: string) => void }) {
  const lookup = useTechnicianQuery("staffing-candidates:" + id + ":" + JSON.stringify(window), signal => workItemStaffingApi.candidates(id, window, signal));
  if (lookup.error) return <ErrorState compact description={lookup.error} onRetry={lookup.reload}/>;
  if (!lookup.data) return <LoadingState compact/>;
  const { eligible, excluded, warnings, planned_start, planned_end } = lookup.data;
  const chosen = eligible.find(row => String(row.technician_id) === selected);
  return <div className="space-y-2">
    <p className="text-small text-cs-muted">{display(planned_start)} → {display(planned_end)}</p>
    {warnings.map(warning => <p className="text-small text-warning-fg" key={warning}>{warning}</p>)}
    {eligible.length ? <Field label="Kỹ thuật viên đủ điều kiện">
      <Select value={selected} onChange={event => onSelect(event.target.value)}>
        <option value="">Chọn kỹ thuật viên</option>
        {eligible.map(row => <option key={row.technician_id} value={row.technician_id}>{row.name ?? "KTV #" + row.technician_id} · {row.score}/100</option>)}
      </Select>
    </Field> : <EmptyState compact title="Không có KTV đủ điều kiện"/>}
    {chosen && <div className="space-y-1 rounded-control bg-cs-surface-2 p-3 text-small">
      <p>Tay nghề {chosen.components.skill}/45 · Tải việc {chosen.components.workload}/35 · Kinh nghiệm {chosen.components.experience}/20</p>
      <p>Đã giữ {chosen.workload_minutes} phút · Ca {chosen.shift.start}–{chosen.shift.end}</p>
      {chosen.reasons.map(reason => <p key={reason}>{reason}</p>)}
    </div>}
    {excluded.length > 0 && <details className="text-small">
      <summary className="cursor-pointer">Không đủ điều kiện ({excluded.length})</summary>
      <ul className="mt-2 space-y-2">{excluded.map(row => <li key={row.technician_id}><b>{row.name ?? "KTV #" + row.technician_id}</b> · {row.reasons.join(" ")}</li>)}</ul>
    </details>}
  </div>;
}

function History({ id }: { id: number }) {
  const [page, setPage] = useState(1);
  const history = useTechnicianQuery("staffing-history:" + id + ":" + page, signal => workItemStaffingApi.history(id, page, signal));
  if (history.error) return <ErrorState compact description={history.error} onRetry={history.reload}/>;
  if (!history.data) return <LoadingState compact/>;
  if (!history.data.data.length) return <EmptyState compact title="Chưa có sự kiện phân công"/>;
  const data = history.data;
  return <>
    <ol className="space-y-2">{data.data.map(event => <li key={event.id} className="rounded-control border border-cs-border p-3 text-small">
      <b>{eventLabels[event.event_type] ?? event.event_type}</b> · {event.technician_name ?? "Chưa ghi nhận"}
      {event.new_values?.role && <span> · {roleLabels[event.new_values.role]}</span>}
      <p className="text-cs-muted">{display(event.occurred_at)}{event.actor_id ? " · Tài khoản #" + event.actor_id : ""}</p>
      {event.new_values?.started_at && <p className="text-cs-muted">
        Thực tế · {display(event.new_values.started_at)}
        {event.new_values.ended_at && " → " + display(event.new_values.ended_at) + " · "
          + Math.max(0, Math.floor((Date.parse(event.new_values.ended_at) - Date.parse(event.new_values.started_at)) / 60000)) + " phút"}
      </p>}
      {!event.new_values?.started_at && ["CANCELLED", "REPLACED", "RELEASED"].includes(event.event_type) && <p className="text-cs-muted">Chưa ghi nhận tham gia</p>}
      {event.reason && <p>{event.reason}</p>}
    </li>)}</ol>
    <Pagination page={data.current_page} totalPages={data.last_page} totalItems={data.total} pageSize={data.per_page} onChange={setPage}/>
  </>;
}
