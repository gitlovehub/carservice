import { useState } from "react";
import { Link, useParams, useSearchParams } from "react-router-dom";
import { Button, DataTable, DateInput, EmptyState, ErrorState, LoadingState, Modal, Pagination, SearchInput, buttonClass, type Column } from "../../components/ui";
import { StatusBadge } from "../../components/ui/Badge";
import { type PageMeta } from "../../services/adminApi";
import { skillLabels, useTechnicianQuery } from "../../services/adminTechnicianApi";
import { workforceHistoryApi, type TechnicianIdentity, type VehicleIdentity, type WorkforceKind, type WorkforceRecord, type WorkforceTechnician, type WorkforceTotals, type WorkforceVehicle } from "../../services/workforceHistoryApi";
import { AdminPage, ClearFilters, FilterSelect, InfoList, PaneSection, StatCard, Toolbar } from "./kit/AdminKit";
import { useDebounced } from "./kit/useDebounced";

const root = "/admin/workforce-history";
const unknown = "Chưa ghi nhận";
const dateFormat = new Intl.DateTimeFormat("vi-VN", { timeZone: "Asia/Ho_Chi_Minh", dateStyle: "short", timeStyle: "short" });
const hourFormat = new Intl.NumberFormat("vi-VN", { maximumFractionDigits: 2 });
const date = (value: string | null) => value ? dateFormat.format(new Date(value)) : unknown;
const hours = (value: number | null) => value == null ? unknown : hourFormat.format(value / 3600) + " giờ";
const roles = { LEAD: "Thợ chính", ASSISTANT: "Thợ hỗ trợ" };
const statuses: Record<string, string> = {
  ASSIGNED: "Đã phân công", IN_PROGRESS: "Đang tham gia", STARTED: "Bắt đầu", COMPLETED: "Hoàn thành phần việc",
  CANCELLED: "Đã hủy", REPLACED: "Đã thay thế", RELEASED: "Đã giải phóng",
};
const filters = ["search", "date_from", "date_to", "technician_id", "service_id", "role", "status", "participation", "source"];
const all = { value: "", label: "Tất cả" };
const listOf = (labels: Record<string, string>) => [all, ...Object.entries(labels).map(([value, label]) => ({ value, label }))];

function apiParams(params: URLSearchParams, term: string, pageKey?: string) {
  const result = new URLSearchParams();
  for (const key of filters) {
    const value = key === "search" ? term : params.get(key);
    if (value) result.set(key, value);
  }
  const page = pageKey ? params.get(pageKey) : null;
  if (page) result.set("page", page);
  return result;
}

function Pager({ meta, onChange }: { meta?: PageMeta; onChange: (page: number) => void }) {
  return meta && <Pagination page={meta.current_page} totalPages={meta.last_page} totalItems={meta.total} pageSize={meta.per_page} onChange={onChange}/>;
}

function Statistics({ totals, technician = false }: { totals: WorkforceTotals | null; technician?: boolean }) {
  return <>
    <div className="mb-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
      <StatCard icon="car" label={technician ? "Xe đã tham gia" : "Xe có ghi nhận"} value={totals ? technician ? totals.participated_vehicles : totals.vehicles : "—"}/>
      <StatCard icon="clipboard" label={technician ? "Phiếu đã tham gia" : "Phiếu có ghi nhận"} value={totals ? technician ? totals.participated_orders : totals.orders : "—"}/>
      <StatCard icon="wrench" label={technician ? "Hạng mục đã tham gia" : "Hạng mục có ghi nhận"} value={totals ? technician ? totals.participated_items : totals.items : "—"}/>
      <StatCard icon="clock" label="Giờ công thực tế trong kỳ" value={totals ? hours(totals.actual_seconds) : "—"}/>
    </div>
    {!!totals && (totals.overlaps_count > 0 || totals.invalid_count > 0) &&
      <p role="status" className="mb-4 rounded-control border border-cs-border p-3 text-small text-warning-fg">
        {totals.overlaps_count} bản ghi chồng lấn, {totals.invalid_count} bản ghi có thời gian bất thường. Những bản ghi này được loại khỏi tổng giờ công.
      </p>}
  </>;
}

export default function WorkforceHistory() {
  const [params, setParams] = useSearchParams();
  const kind: WorkforceKind = params.get("tab") === "technicians" ? "technicians" : "vehicles";
  const search = params.get("search") ?? "";
  const term = useDebounced(search.trim());
  const searching = term !== search.trim();
  const summaryQuery = apiParams(params, term);
  const pageQuery = apiParams(params, term, "page");
  const options = useTechnicianQuery("workforce:options", workforceHistoryApi.options);
  const summary = useTechnicianQuery("workforce:summary:" + summaryQuery, signal => workforceHistoryApi.summary(summaryQuery, signal));
  const change = (key: string, value: string) => {
    setParams(previous => {
      const next = new URLSearchParams(previous);
      if (value) next.set(key, value);
      else next.delete(key);
      if (key !== "page") next.delete("page");
      return next;
    }, { replace: true });
  };

  return <AdminPage title="Lịch sử nhân công" description="Tra cứu phân công và thời gian tham gia theo xe hoặc kỹ thuật viên">
    <div className="mb-4 flex flex-wrap gap-2" role="group" aria-label="Cách tra cứu">
      <Button aria-pressed={kind === "vehicles"} variant={kind === "vehicles" ? "primary" : "secondary"} onClick={() => change("tab", "")}>Theo phương tiện</Button>
      <Button aria-pressed={kind === "technicians"} variant={kind === "technicians" ? "primary" : "secondary"} onClick={() => change("tab", "technicians")}>Theo kỹ thuật viên</Button>
    </div>
    <Statistics totals={searching ? null : summary.data} technician={kind === "technicians"}/>
    {summary.error && !searching && <ErrorState compact description={summary.error} onRetry={summary.reload}/>}
    <Toolbar>
      <SearchInput value={search} onChange={value => change("search", value.slice(0, 120))} placeholder="Biển số, VIN, khách, phiếu, KTV, dịch vụ"/>
      <div className="grid grid-cols-2 gap-2">
        <FieldDate label="Từ ngày" value={params.get("date_from") ?? ""} max={params.get("date_to") ?? undefined} onChange={value => change("date_from", value)}/>
        <FieldDate label="Đến ngày" value={params.get("date_to") ?? ""} min={params.get("date_from") ?? undefined} onChange={value => change("date_to", value)}/>
      </div>
      <FilterSelect label="Kỹ thuật viên" value={params.get("technician_id") ?? ""} onChange={value => change("technician_id", value)}
        options={[all, ...(options.data?.technicians ?? []).map(row => ({ value: String(row.id), label: row.name }))]}/>
      <FilterSelect label="Dịch vụ" value={params.get("service_id") ?? ""} onChange={value => change("service_id", value)}
        options={[all, ...(options.data?.services ?? []).map(row => ({ value: String(row.id), label: row.name }))]}/>
      <FilterSelect label="Vai trò" value={params.get("role") ?? ""} onChange={value => change("role", value)} options={listOf(roles)}/>
      <FilterSelect label="Trạng thái" value={params.get("status") ?? ""} onChange={value => change("status", value)}
        options={listOf(Object.fromEntries(Object.entries(statuses).filter(([key]) => key !== "STARTED")))}/>
      <FilterSelect label="Tham gia" value={params.get("participation") ?? ""} onChange={value => change("participation", value)}
        options={listOf({ STARTED: "Đã bắt đầu", NOT_STARTED: "Chưa bắt đầu" })}/>
      <FilterSelect label="Nguồn" value={params.get("source") ?? ""} onChange={value => change("source", value)}
        options={listOf({ SYSTEM: "Phân công hệ thống", LEGACY: "Dữ liệu cũ" })}/>
      <ClearFilters active={filters.some(key => params.has(key))} onClear={() => setParams(kind === "technicians" ? { tab: kind } : {}, { replace: true })}/>
    </Toolbar>
    {options.error && <ErrorState compact description={options.error} onRetry={options.reload}/>}
    <p className="mb-3 text-small text-cs-muted">Kỳ báo cáo dùng ngày Việt Nam. Bản ghi đã bắt đầu được lọc theo thời gian tham gia giao với kỳ. Chưa bắt đầu dùng ngày giao, dữ liệu cũ dùng ngày tiếp nhận phiếu.</p>
    {kind === "vehicles" ? <VehicleTable params={pageQuery} back={params} searching={searching} onPage={page => change("page", String(page))}/>
      : <TechnicianTable params={pageQuery} back={params} searching={searching} onPage={page => change("page", String(page))}/>}
  </AdminPage>;
}

function FieldDate({ label, value, min, max, onChange }: { label: string; value: string; min?: string; max?: string; onChange: (value: string) => void }) {
  return <label className="text-caption text-cs-muted">{label}<DateInput value={value} min={min} max={max} onChange={event => onChange(event.target.value)}/></label>;
}

function detailLink(kind: WorkforceKind, id: number, back: URLSearchParams) {
  return { pathname: root + "/" + kind + "/" + id, search: back.toString() };
}

type TableProps = { params: URLSearchParams; back: URLSearchParams; searching: boolean; onPage: (page: number) => void };

function VehicleTable({ params, back, searching, onPage }: TableProps) {
  const result = useTechnicianQuery("workforce:vehicles:" + params, signal => workforceHistoryApi.vehicles(params, signal));
  const columns: Column<WorkforceVehicle>[] = [
    { key: "plate", header: "Biển số", primary: true, render: row => <b>{row.license_plate ?? unknown}{row.is_deleted && <small className="block text-cs-muted">Xe đã xóa mềm</small>}</b> },
    { key: "vehicle", header: "Hãng / dòng xe", render: row => [row.brand, row.model].filter(Boolean).join(" ") || unknown },
    { key: "customer", header: "Chủ xe hiện tại", render: row => row.customer_name ?? unknown },
    { key: "orders", header: "Phiếu", render: row => row.orders },
    { key: "items", header: "Hạng mục", render: row => row.items },
    { key: "staff", header: "KTV đã tham gia", render: row => row.technicians },
    { key: "hours", header: "Giờ công", render: row => hours(row.actual_seconds) },
    { key: "last", header: "Tham gia gần nhất", render: row => date(row.last_participation_at) },
    { key: "detail", header: "Chi tiết", render: row => <Link className={buttonClass({ size: "sm" })} to={detailLink("vehicles", row.id, back)}>Xem lịch sử</Link> },
  ];
  return <DataTable caption="Lịch sử nhân công theo xe" columns={columns} rows={searching ? [] : result.data?.data ?? []}
    rowKey={row => row.id} loading={searching || result.loading} error={searching ? undefined : result.error || undefined} onRetry={result.reload}
    footer={!searching && <Pager meta={result.data?.meta} onChange={onPage}/>}/>;
}

function currentSkills(row: TechnicianIdentity) {
  const level = row.level && row.level in skillLabels ? skillLabels[row.level as keyof typeof skillLabels] : row.level;
  return <span>{level ?? unknown}<small className="block text-cs-muted">{row.specialties.map(item => item.name + (item.is_active ? "" : " (ngừng)")).join(", ") || "Chưa ghi nhận chuyên môn"}</small></span>;
}

function TechnicianTable({ params, back, searching, onPage }: TableProps) {
  const result = useTechnicianQuery("workforce:technicians:" + params, signal => workforceHistoryApi.technicians(params, signal));
  const columns: Column<WorkforceTechnician>[] = [
    { key: "name", header: "Kỹ thuật viên", primary: true, render: row => <b>{row.name ?? unknown}{row.employee_status === "INACTIVE" && <small className="block text-cs-muted">Đã ngừng hoạt động</small>}</b> },
    { key: "skills", header: "Tay nghề / chuyên môn hiện tại", render: currentSkills },
    { key: "vehicles", header: "Xe", render: row => row.participated_vehicles },
    { key: "orders", header: "Phiếu", render: row => row.participated_orders },
    { key: "items", header: "Hạng mục", render: row => row.participated_items },
    { key: "completed", header: "Hạng mục hoàn thành", render: row => row.completed_items },
    { key: "assignments", header: "Phân công hoàn thành", render: row => row.completed_assignments },
    { key: "roles", header: "Lần làm chính / hỗ trợ", render: row => row.lead_count + " / " + row.assistant_count },
    { key: "hours", header: "Giờ công", render: row => hours(row.actual_seconds) },
    { key: "detail", header: "Chi tiết", render: row => <Link className={buttonClass({ size: "sm" })} to={detailLink("technicians", row.id, back)}>Xem lịch sử</Link> },
  ];
  return <DataTable caption="Lịch sử nhân công theo kỹ thuật viên" columns={columns} rows={searching ? [] : result.data?.data ?? []}
    rowKey={row => row.id} loading={searching || result.loading} error={searching ? undefined : result.error || undefined} onRetry={result.reload}
    footer={!searching && <Pager meta={result.data?.meta} onChange={onPage}/>}/>;
}

export function WorkforceHistoryDetail() {
  const { kind, id } = useParams();
  const key = Number(id);
  if ((kind !== "vehicles" && kind !== "technicians") || !Number.isSafeInteger(key) || key < 1) {
    return <AdminPage title="Lịch sử nhân công"><ErrorState compact description="Đường dẫn lịch sử không hợp lệ."/></AdminPage>;
  }
  return <Detail key={kind + ":" + key} kind={kind} id={key}/>;
}

function Detail({ kind, id }: { kind: WorkforceKind; id: number }) {
  const [params, setParams] = useSearchParams();
  const [selected, setSelected] = useState<number | null>(null);
  const back = new URLSearchParams(params);
  back.delete("detail_page");
  if (kind === "technicians") back.set("tab", "technicians");
  else back.delete("tab");
  const query = apiParams(params, params.get("search") ?? "", "detail_page");
  const result = useTechnicianQuery("workforce:" + kind + ":" + id + ":" + query, signal => workforceHistoryApi.detail(kind, id, query, signal));
  const entity = result.data?.entity;
  const vehicle = entity && "license_plate" in entity ? entity as VehicleIdentity : null;
  const staff = entity && "name" in entity ? entity as TechnicianIdentity : null;
  const columns: Column<WorkforceRecord>[] = [
    { key: "order", header: "Xe / phiếu", primary: true, render: row => <>
      <b>{row.license_plate ?? unknown}</b>
      <Link className="block text-cs-accent-text hover:underline" to={"/admin/repair-orders?order=" + row.repair_order_id}>{row.repair_order_code}</Link>
      <StatusBadge domain="repair" status={row.order_status}/>
      {row.order_customer_name && <p className="text-cs-muted">Khách trên phiếu · {row.order_customer_name}</p>}
    </> },
    { key: "item", header: "Dịch vụ và hạng mục", render: row => <>
      <b>{row.service_name ?? unknown}</b>{row.service_name && !row.historical_labels.service && <small className="ml-1 text-cs-muted">(hiện tại)</small>}
      <p>{row.item_description ?? unknown}{row.item_description && !row.historical_labels.item && <small className="ml-1 text-cs-muted">(hiện tại)</small>}</p>
      <StatusBadge domain="workItem" status={row.item_status}/>
    </> },
    { key: "staff", header: "Kỹ thuật viên", render: row => <>
      <b>{row.technician_name ?? unknown}</b>{row.technician_name && !row.historical_labels.technician && <small className="ml-1 text-cs-muted">(hiện tại)</small>}
      <p>{row.role ? roles[row.role] : "Chưa rõ vai trò"}</p>
      <p className="text-cs-muted">{row.source === "LEGACY" ? "Dữ liệu cũ" : statuses[row.status ?? ""] ?? unknown}</p>
    </> },
    { key: "time", header: "Thời gian", render: row => <div className="text-small">
      <p>Dự kiến · {row.planned_start && row.planned_end ? date(row.planned_start) + " → " + date(row.planned_end) : unknown}</p>
      <p>Thực tế · {row.started_at ? date(row.started_at) + (row.ended_at ? " → " + date(row.ended_at) : " · Chưa kết thúc") : unknown}</p>
      {!row.started_at && <p className="text-cs-muted">Ngày ghi nhận · {date(row.reference_at)}</p>}
      <p>{row.overlaps ? "Chồng lấn · không cộng" : row.invalid_interval ? "Khoảng bất thường · không cộng" : hours(row.actual_seconds)}</p>
    </div> },
    { key: "history", header: "Timeline", render: row => row.assignment_id !== null
      ? <Button size="sm" onClick={() => setSelected(row.assignment_id)}>Xem sự kiện</Button> : "—" },
  ];

  return <AdminPage title={vehicle ? "Lịch sử xe " + (vehicle.license_plate ?? "#" + id) : staff ? "Lịch sử KTV " + (staff.name ?? "#" + id) : "Chi tiết lịch sử nhân công"}
    actions={<>
      <Link className={buttonClass({})} to={{ pathname: root, search: back.toString() }}>Về danh sách</Link>
      {vehicle && <Link className={buttonClass({})} to={"/admin/maintenance-history?search=" + encodeURIComponent(vehicle.vin ?? vehicle.license_plate ?? "")}>Lịch sử bảo dưỡng</Link>}
      {staff && <Link className={buttonClass({})} to="/admin/staff">Nhân sự</Link>}
    </>}>
    {vehicle && <PaneSection title="Phương tiện" icon="car"><InfoList items={[
      { label: "Hãng / dòng xe", value: [vehicle.brand, vehicle.model].filter(Boolean).join(" ") || unknown },
      { label: "VIN", value: vehicle.vin ?? unknown },
      { label: "Chủ xe hiện tại", value: vehicle.customer_name ?? unknown },
      ...(vehicle.is_deleted ? [{ label: "Trạng thái hồ sơ", value: "Đã xóa mềm" }] : []),
    ]}/></PaneSection>}
    {staff && <PaneSection title="Hồ sơ kỹ thuật viên hiện tại" icon="wrench"><InfoList items={[
      { label: "Tay nghề và chuyên môn", value: currentSkills(staff) },
      { label: "Kinh nghiệm", value: staff.experience_years == null ? unknown : staff.experience_years + " năm" },
      { label: "Trạng thái", value: staff.employee_status === "INACTIVE" ? "Đã ngừng hoạt động" : staff.employee_status === "ACTIVE" ? "Đang hoạt động" : unknown },
      { label: "Hạng mục hoàn thành", value: result.data?.summary.completed_items ?? "—" },
      { label: "Phân công hoàn thành", value: result.data?.summary.completed_assignments ?? "—" },
      { label: "Lần làm chính / hỗ trợ", value: (result.data?.summary.lead_count ?? "—") + " / " + (result.data?.summary.assistant_count ?? "—") },
    ]}/></PaneSection>}
    <Statistics totals={result.data?.summary ?? null} technician={kind === "technicians"}/>
    {filters.some(key => params.has(key)) && <p className="mb-3 text-small text-cs-muted">Chi tiết đang áp dụng bộ lọc của danh sách.</p>}
    <DataTable caption="Phiếu, hạng mục và người thực hiện" columns={columns} rows={result.data?.data ?? []}
      rowKey={row => row.assignment_id === null ? "legacy-" + row.work_item_id : "assignment-" + row.assignment_id}
      loading={result.loading} error={result.error || undefined} onRetry={result.reload}
      footer={<Pager meta={result.data?.meta} onChange={page => {
        setParams(previous => { const next = new URLSearchParams(previous); next.set("detail_page", String(page)); return next; }, { replace: true });
      }}/>}/>
    {selected !== null && <Timeline key={selected} id={selected} onClose={() => setSelected(null)}/>}
  </AdminPage>;
}

function Timeline({ id, onClose }: { id: number; onClose: () => void }) {
  const [page, setPage] = useState(1);
  const result = useTechnicianQuery("workforce:events:" + id + ":" + page, signal => workforceHistoryApi.events(id, page, signal));
  return <Modal open title="Dòng sự kiện phân công" onClose={onClose}>
    {result.error ? <ErrorState compact description={result.error} onRetry={result.reload}/> : result.loading ? <LoadingState compact/>
      : result.data?.data.length ? <>
        <ol className="mb-4 space-y-3">{result.data.data.map(event => <li key={event.id} className="rounded-control border border-cs-border p-3 text-small">
          <b>{statuses[event.event_type] ?? event.event_type}</b> · {date(event.occurred_at)}
          <p className="text-cs-muted">{event.actor_id ? "Tài khoản #" + event.actor_id : "Chưa ghi nhận người thao tác"}</p>
          {event.old_values?.status && event.new_values?.status && <p>{statuses[event.old_values.status] ?? event.old_values.status} → {statuses[event.new_values.status] ?? event.new_values.status}</p>}
          {event.reason && <p>{event.reason}</p>}
        </li>)}</ol>
        <Pager meta={result.data.meta} onChange={setPage}/>
      </> : <EmptyState compact title="Chưa có sự kiện"/>}
  </Modal>;
}
