import { ToastError } from "../../components/ui/ToastError";
import { useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { Button, DataTable, Dropdown, Field, Input, Modal, NEWEST_FIRST, Pagination, SearchInput, Select, buttonClass, useTableSort, type Column } from "../../components/ui";
import { Badge } from "../../components/ui/Badge";
import { useAppFeedback } from "../../components/ui/feedbackContext";
import { adminApi, errorMessage, fmtDate, type AdminStaff, type StaffLevel, type StaffRole } from "../../services/adminApi";
import { AdminPage, ClearFilters, FilterSelect, Person, Pill, StatCard, Toggle, Toolbar } from "./kit/AdminKit";
import { useDebounced } from "./kit/useDebounced";
import { usePaged } from "./kit/usePaged";
import { adminTechnicianApi, skillLabels, useTechnicianQuery } from "../../services/adminTechnicianApi";
import { SpecialtyCatalogModal, TechnicianProfileModal, TechnicianScheduleModal } from "./TechnicianSpecialties";
import { useFieldErrors, type FieldErrors } from "../../components/ui/useFieldErrors";

const roleLabel: Record<StaffRole, string> = { ADVISOR: "Cố vấn dịch vụ", TECHNICIAN: "Kỹ thuật viên" };

type Draft = { name: string; email: string; phone: string; role: StaffRole; status: "ACTIVE" | "INACTIVE"; sendInvite: boolean };
const emptyDraft: Draft = { name: "", email: "", phone: "", role: "TECHNICIAN", status: "ACTIVE", sendInvite: true };

/** Nhân sự — dữ liệu thật từ /api/admin/staff (employees + accounts + technician_profiles). */
export default function Staff() {
  const navigate = useNavigate();
  const { notify, confirm } = useAppFeedback();
  const [search, setSearch] = useState("");
  const [role, setRole] = useState<"all" | StaffRole>("all");
  const [status, setStatus] = useState<"all" | "ACTIVE" | "INACTIVE">("all");
  const [specialty, setSpecialty] = useState("all");
  const [level, setLevel] = useState<StaffLevel | "all">("all");
  const [showCatalog, setShowCatalog] = useState(false);
  const [profile, setProfile] = useState<AdminStaff | null>(null);
  const [schedule, setSchedule] = useState<AdminStaff | null>(null);
  const [editing, setEditing] = useState<AdminStaff | null>(null);
  const [draft, setDraft] = useState<Draft | null>(null);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState("");
  const term = useDebounced(search.trim());

  const tableSort = useTableSort(NEWEST_FIRST);
  const params = { search: term, role, status, specialty_id: specialty, level, ...tableSort.params };
  const catalog = useTechnicianQuery("specialty-catalog", adminTechnicianApi.specialties, true);
  const list = useTechnicianQuery(`staff:${JSON.stringify(params)}`, signal => adminApi.staff(params, signal), true);
  const searching = term !== search.trim();
  const result = searching ? null : list.data;
  const { pageRows, pagination, setPage } = usePaged(result?.data ?? [], 10);

  const fieldErrors = useFieldErrors();
  const setField = (patch: Partial<Draft>) => { fieldErrors.clear(...Object.keys(patch)); setDraft(current => current && { ...current, ...patch }); };
  const open = (person: AdminStaff | null) => {
    setEditing(person);
    setFormError("");
    fieldErrors.reset();
    setDraft(person ? {
      name: person.name, email: person.email ?? "", phone: person.phone ?? "", role: person.role,
      status: person.status, sendInvite: false,
    } : emptyDraft);
  };

  const payload = (d: Draft) => ({
    name: d.name.trim(), email: d.email.trim(), phone: d.phone.trim(), role: d.role, status: d.status,
  });

  const save = async () => {
    if (!draft) return;
    const problems: FieldErrors = {};
    if (!draft.name.trim()) problems.name = "Nhập họ tên.";
    if (!/^\S+@\S+\.\S+$/.test(draft.email.trim())) problems.email = "Nhập email hợp lệ.";
    if (!/^0\d{9,10}$/.test(draft.phone.trim())) problems.phone = "Số điện thoại gồm 10–11 số, bắt đầu bằng 0.";
    setFormError("");
    if (fieldErrors.show(problems)) return;
    setSaving(true);
    try {
      const response = editing
        ? await adminApi.updateStaff(editing.id, payload(draft))
        : await adminApi.createStaff({ ...payload(draft), send_invite: draft.sendInvite });
      notify(response.message + (!editing && draft.sendInvite ? " Đã gửi email để nhân viên tự đặt mật khẩu." : ""), "success");
      setDraft(null);
      list.reload();
    } catch (error) {
      fieldErrors.showApi(error, { name: "name", full_name: "name", email: "email", phone: "phone", role: "role", specialty: "specialty" });
    } finally {
      setSaving(false);
    }
  };

  const toggleStatus = async (person: AdminStaff) => {
    const leaving = person.status === "ACTIVE";
    if (leaving && !await confirm({ title: `Chuyển ${person.name} sang Nghỉ việc?`, description: "Nhân viên sẽ không được phân công phiếu mới; tài khoản đăng nhập bị tạm ngừng và các phiên đăng nhập bị thu hồi. Có thể cho đi làm lại bất cứ lúc nào.", confirmText: "Chuyển sang nghỉ việc", variant: "warning" })) return;
    try {
      const response = await adminApi.updateStaff(person.id, { ...payload({ ...emptyDraft, name: person.name, email: person.email ?? "", phone: person.phone ?? "", role: person.role, status: person.status }), status: leaving ? "INACTIVE" : "ACTIVE" });
      notify(response.message, "success");
      list.reload();
    } catch (error) {
      notify(errorMessage(error), "error");
    }
  };

  const columns: Column<AdminStaff>[] = [
    { key: "name", header: "Nhân viên", primary: true, render: s => <Person name={s.name} sub={s.email ?? undefined}/> },
    { key: "phone", header: "Số điện thoại", render: s => <span className="whitespace-nowrap tabular-nums">{s.phone ?? "—"}</span> },
    { key: "role", sortKey: "role", header: "Vai trò", render: s => <Pill tone={s.role === "ADVISOR" ? "info" : "violet"}>{roleLabel[s.role]}</Pill> },
    { key: "specialty", header: "Chuyên môn", render: s => s.role === "TECHNICIAN" ? <div>
      <span>{s.specialties?.length ? s.specialties.map(item => item.name + (item.is_active ? "" : " (ngừng)")).join(", ") : s.specialty ? "Cũ · " + s.specialty : "—"}</span>
      <small className="block text-cs-muted">{s.level ? skillLabels[s.level] : "Chưa ghi nhận tay nghề"}{s.experience_years != null ? " · " + s.experience_years + " năm" : ""}</small>
    </div> : "—" },
    { key: "joined", sortKey: "joined", header: "Ngày vào", hideOnMobile: true, render: s => <span className="tabular-nums text-cs-text-2">{fmtDate(s.joined_at)}</span> },
    { key: "status", sortKey: "status", header: "Trạng thái", render: s => <Badge tone={s.status === "ACTIVE" ? "success" : "neutral"}>{s.status === "ACTIVE" ? "Đang làm" : "Nghỉ việc"}</Badge> },
  ];

  return <AdminPage title="Nhân sự" description="Danh sách cố vấn dịch vụ và kỹ thuật viên" demo={false}
    actions={<>
      <Link to="/admin/audit-logs?tab=advisors" className={buttonClass({ variant: "outline", className: "max-sm:hidden" })}>Hoạt động cố vấn</Link>
      <Button icon="tag" onClick={() => setShowCatalog(true)}>Danh mục chuyên môn</Button>
      <Button variant="primary" icon="plus" onClick={() => open(null)}>Thêm nhân viên</Button>
    </>}>
    <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <StatCard icon="users" tone="brand" label="Tổng nhân viên" value={result?.summary.total ?? "—"}/>
      <StatCard icon="check" tone="success" label="Đang làm" value={result?.summary.active ?? "—"}/>
      <StatCard icon="user" tone="info" label="Cố vấn dịch vụ" value={result?.summary.advisors ?? "—"}/>
      <StatCard icon="wrench" tone="violet" label="Kỹ thuật viên" value={result?.summary.technicians ?? "—"}/>
    </div>
    <Toolbar>
      <SearchInput value={search} onChange={value => { setSearch(value); setPage(1); }} placeholder="Tìm theo tên, SĐT, email…"/>
      <FilterSelect label="Vai trò" value={role} onChange={value => { setRole(value); if (value === "ADVISOR") { setLevel("all"); setSpecialty("all"); } setPage(1); }} options={[{ value: "all", label: "Tất cả" }, { value: "ADVISOR", label: "Cố vấn dịch vụ" }, { value: "TECHNICIAN", label: "Kỹ thuật viên" }]}/>
      <FilterSelect label="Trạng thái" value={status} onChange={value => { setStatus(value); setPage(1); }} options={[{ value: "all", label: "Tất cả" }, { value: "ACTIVE", label: "Đang làm" }, { value: "INACTIVE", label: "Nghỉ việc" }]}/>
      {role !== "ADVISOR" && <>
        <FilterSelect label="Chuyên môn" value={specialty} onChange={value => { setSpecialty(value); setPage(1); }}
          options={[{ value: "all", label: "Tất cả" }, ...(catalog.data ?? []).map(item => ({ value: String(item.id), label: item.name + (item.is_active ? "" : " (ngừng)") }))]}/>
        <FilterSelect label="Tay nghề chung" value={level} onChange={value => { setLevel(value as StaffLevel | "all"); setPage(1); }}
          options={[{ value: "all", label: "Tất cả" }, ...Object.entries(skillLabels).map(([value, label]) => ({ value, label }))]}/>
      </>}
      <ClearFilters active={search !== "" || role !== "all" || status !== "all" || specialty !== "all" || level !== "all" || !tableSort.isDefault}
        onClear={() => { setSearch(""); setRole("all"); setStatus("all"); setSpecialty("all"); setLevel("all"); tableSort.reset(); setPage(1); }}/>
    </Toolbar>
    <DataTable sort={tableSort.sort} onSort={tableSort.toggle} caption="Danh sách nhân viên" columns={columns} rows={pageRows} rowKey={s => s.id}
      loading={searching || list.loading} error={searching ? undefined : list.error || undefined} onRetry={list.reload}
      actions={s => <>
        <Dropdown label={`Thao tác khác cho ${s.name}`} items={[
          { label: "Chỉnh sửa", icon: "edit", onSelect: () => open(s) },
          ...(s.role === "TECHNICIAN" ? [
            { label: "Hồ sơ kỹ thuật viên", icon: "wrench" as const, onSelect: () => setProfile(s) },
            { label: "Lịch làm việc", icon: "calendar" as const, onSelect: () => setSchedule(s) },
            ...(s.technician_profile_id ? [{ label: "Lịch sử nhân công", icon: "history" as const, onSelect: () => navigate("/admin/workforce-history/technicians/" + s.technician_profile_id + "?tab=technicians") }] : []),
          ] : []),
          { label: s.status === "ACTIVE" ? "Chuyển sang nghỉ việc" : "Cho đi làm lại", icon: s.status === "ACTIVE" ? "lock" : "refresh", onSelect: () => { void toggleStatus(s); } },
        ]}/>
      </>}
      footer={<Pagination {...pagination}/>}/>

    <Modal open={draft !== null} onClose={() => setDraft(null)} dismissible={!saving} title={editing ? "Sửa nhân viên" : "Thêm nhân viên"}
      footer={<><Button disabled={saving} onClick={() => setDraft(null)}>Huỷ</Button><Button variant="primary" icon="check" loading={saving} loadingText="Đang lưu..." onClick={() => void save()}>Lưu</Button></>}>
      {draft && <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Họ tên" required error={fieldErrors.errors.name} className="sm:col-span-2"><Input value={draft.name} maxLength={100} onChange={e => setField({ name: e.target.value })}/></Field>
        <Field label="Email" required error={fieldErrors.errors.email} hint={editing ? "Đổi email sẽ đăng xuất nhân viên và báo tới cả email cũ, email mới." : "Dùng để đăng nhập."}><Input type="email" value={draft.email} onChange={e => setField({ email: e.target.value })}/></Field>
        <Field label="Số điện thoại" required error={fieldErrors.errors.phone}><Input inputMode="tel" maxLength={11} value={draft.phone} onChange={e => setField({ phone: e.target.value })}/></Field>
        <Field label="Vai trò" required error={fieldErrors.errors.role}><Select value={draft.role} onChange={e => setField({ role: e.target.value as StaffRole })}>
          <option value="ADVISOR">Cố vấn dịch vụ</option><option value="TECHNICIAN">Kỹ thuật viên</option>
        </Select></Field>
        <div className="flex items-center gap-3 sm:col-span-2">
          <Toggle checked={draft.status === "ACTIVE"} onChange={v => setDraft({ ...draft, status: v ? "ACTIVE" : "INACTIVE" })} label="Đang làm"/>
          <span className="text-small text-cs-text">{draft.status === "ACTIVE" ? "Đang làm" : "Nghỉ việc (tài khoản tạm ngừng)"}</span>
        </div>
        {!editing && <div className="flex items-center gap-3 sm:col-span-2">
          <Toggle checked={draft.sendInvite} onChange={v => setDraft({ ...draft, sendInvite: v })} label="Gửi email kích hoạt"/>
          <span className="text-small text-cs-text">Gửi email mã OTP để nhân viên tự đặt mật khẩu</span>
        </div>}
        <ToastError message={formError}/>
      </div>}
    </Modal>
    {showCatalog && <SpecialtyCatalogModal onClose={() => setShowCatalog(false)} onSaved={() => { catalog.reload(); list.reload(); }}/>}
    {profile && <TechnicianProfileModal id={profile.id} onClose={() => setProfile(null)} onSaved={list.reload}/>}
    {schedule && <TechnicianScheduleModal id={schedule.id} name={schedule.name} onClose={() => setSchedule(null)}/>}
  </AdminPage>;
}
