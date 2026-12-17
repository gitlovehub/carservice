import { useCallback, useEffect, useMemo, useState } from "react";
import { Link, useLocation, useParams, useSearchParams } from "react-router-dom";
import { Button, DataTable, DateInput, Drawer, EmptyState, ErrorState, LoadingState, Pagination, SearchInput, type Column } from "../../components/ui";
import { StatusBadge } from "../../components/ui/Badge";
import { buttonClass } from "../../components/ui/buttonClass";
import { errorMessage } from "../../services/adminApi";
import { LIVE_EVENT } from "../../services/liveSync";
import { adminMaintenanceHistoryApi, type FinishedStatus, type HistoryOrder, type HistoryOrderDetail, type HistoryVehicleRow } from "../../services/adminMaintenanceHistoryApi";
import { AdminPage, ClearFilters, FilterSelect, InfoList, PaneSection, StatCard, Toolbar } from "./kit/AdminKit";
import { vnd } from "./kit/format";

import { useDebounced } from "./kit/useDebounced";

const historyPath = "/admin/maintenance-history";
const unknown = "Chưa ghi nhận";
const dateFormat = new Intl.DateTimeFormat("vi-VN", {
  timeZone: "Asia/Ho_Chi_Minh", dateStyle: "short", timeStyle: "short",
});
const date = (value: string | null) => {
  const timestamp = value ? Date.parse(value) : NaN;
  return Number.isFinite(timestamp) ? dateFormat.format(timestamp) : unknown;
};
const cost = (value: string) => vnd(Number(value));
const duration = (start: string | null, end: string | null) => {
  const elapsed = start && end ? Date.parse(end) - Date.parse(start) : NaN;
  if (!Number.isFinite(elapsed) || elapsed < 0) return unknown;
  if (elapsed < 60000) return "Dưới 1 phút";
  return Math.floor(elapsed / 60000) + " phút";
};

const vehicleColumns = (returnSearch: string): Column<HistoryVehicleRow>[] => [
  { key: "plate", header: "Biển số", primary: true, render: vehicle => <b>{vehicle.license_plate ?? unknown}{vehicle.is_deleted && <small className="block text-cs-muted">Đã xóa khỏi danh sách xe</small>}</b> },
  { key: "brand", header: "Hãng", render: vehicle => vehicle.brand ?? "—" },
  { key: "model", header: "Dòng xe", render: vehicle => vehicle.model ?? "—" },
  { key: "customer", header: "Khách hàng", render: vehicle => vehicle.customer?.full_name ?? unknown },
  { key: "visits", header: "Số lượt", render: vehicle => vehicle.visit_count },
  { key: "last", header: "Lần gần nhất", render: vehicle => date(vehicle.last_completed_at) },
  { key: "action", header: "Chi tiết", render: vehicle => <Link className={buttonClass({ size: "sm" })} to={historyPath + "/" + vehicle.id} state={{ returnSearch }}>Xem lịch sử</Link> },
];

function useHistoryRequest<T>(load: ((signal: AbortSignal) => Promise<T>) | null) {
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState<{
    load: typeof load; attempt: number; data: T | null; error: string;
  } | null>(null);

  useEffect(() => {
    if (!load) return;
    let active: AbortController | undefined;
    const request = () => {
      active?.abort();
      const controller = new AbortController();
      active = controller;
      void load(controller.signal).then(data => {
        if (!controller.signal.aborted) setResult({ load, attempt, data, error: "" });
      }).catch((error: unknown) => {
        if (!controller.signal.aborted) setResult({ load, attempt, data: null, error: errorMessage(error) });
      });
    };
    request();
    window.addEventListener(LIVE_EVENT, request);
    return () => {
      active?.abort();
      window.removeEventListener(LIVE_EVENT, request);
    };
  }, [load, attempt]);

  const ready = result !== null && result.load === load && result.attempt === attempt;
  return {
    data: ready ? result.data : null,
    previous: result?.data ?? null,
    error: ready ? result.error : "",
    loading: load !== null && !ready,
    reload: () => setAttempt(previous => previous + 1),
  };
}

export default function MaintenanceHistory() {
  const [filters, setFilters] = useSearchParams();
  const pageValue = Number(filters.get("page"));
  const page = Number.isInteger(pageValue) && pageValue > 0 && pageValue <= 2147483647 ? pageValue : 1;
  const search = filters.get("search") ?? "";
  const service = filters.get("service") ?? "all";
  const rawStatus = filters.get("status");
  const status: FinishedStatus | "all" = rawStatus === "COMPLETED" || rawStatus === "HANDED_OVER" ? rawStatus : "all";
  const from = filters.get("from") ?? "";
  const to = filters.get("to") ?? "";
  const change = (name: string, value: string) => {
    const next = new URLSearchParams(filters);
    if (name !== "page") next.delete("page");
    if (value && value !== "all" || name === "search" && value) next.set(name, value);
    else next.delete(name);
    setFilters(next, { replace: true });
  };
  const term = useDebounced(search.trim());
  const load = useCallback((signal: AbortSignal) => adminMaintenanceHistoryApi.list({
    page, search: term, date_from: from, date_to: to,
    service_id: service === "all" ? undefined : Number(service),
    status: status === "all" ? undefined : status,
  }, signal), [page, term, from, to, service, status]);
  const result = useHistoryRequest(load);
  const searching = term !== search.trim();
  const data = searching ? null : result.data;
  const summary = (data ?? result.previous)?.summary;
  const services = (data ?? result.previous)?.services ?? [];
  const meta = data?.meta;

  return <AdminPage title="Lịch sử bảo dưỡng">
    <div className="mb-5 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
      <StatCard icon="car" label="Tổng số xe đã bảo dưỡng" value={summary?.vehicles ?? "—"}/>
      <StatCard icon="history" tone="violet" label="Tổng lượt bảo dưỡng" value={summary?.visits ?? "—"}/>
      <StatCard icon="clock" tone="success" label="Lượt trong tháng" value={summary?.visits_this_month ?? "—"}/>
    </div>
    <Toolbar>
      <SearchInput value={search} onChange={value => change("search", value)} placeholder="Biển số, VIN, tên khách, số điện thoại"/>
      <div className="grid w-full grid-cols-2 gap-2 sm:w-auto">
        <label className="min-w-0 text-caption text-cs-muted">Hoàn thành từ ngày
          <DateInput value={from} max={to || undefined} onChange={({ target }) => { change("from", target.value); }}/>
        </label>
        <label className="min-w-0 text-caption text-cs-muted">Đến ngày
          <DateInput value={to} min={from || undefined} onChange={({ target }) => { change("to", target.value); }}/>
        </label>
      </div>
      <FilterSelect label="Dịch vụ" value={service} onChange={value => change("service", value)}
        options={[{ value: "all", label: "Tất cả" }, ...services.map(item => ({ value: String(item.id), label: item.name }))]}/>
      <FilterSelect label="Trạng thái phiếu" value={status} onChange={value => change("status", value)}
        options={[{ value: "all", label: "Tất cả" }, { value: "COMPLETED", label: "Hoàn thành" }, { value: "HANDED_OVER", label: "Đã bàn giao" }]}/>
      <ClearFilters active={!!(search || from || to) || service !== "all" || status !== "all"}
        onClear={() => setFilters({}, { replace: true })}/>
    </Toolbar>
    <DataTable caption="Xe đã bảo dưỡng" columns={vehicleColumns(filters.toString())} rows={data?.data ?? []} rowKey={vehicle => vehicle.id}
      loading={searching || result.loading} error={searching ? undefined : result.error || undefined} onRetry={result.reload}
      footer={meta && <Pagination page={meta.current_page} totalPages={meta.last_page} totalItems={meta.total} pageSize={meta.per_page} onChange={value => change("page", String(value))}/>}/>
  </AdminPage>;
}

export function MaintenanceVehicleHistory() {
  const { vehicleId } = useParams();
  const id = Number(vehicleId);
  if (!Number.isSafeInteger(id) || id < 1) {
    return <AdminPage title="Lịch sử xe"><ErrorState description="Mã xe không hợp lệ."/></AdminPage>;
  }
  return <VehicleHistory key={id} id={id}/>;
}

function VehicleHistory({ id }: { id: number }) {
  const { state } = useLocation();
  const returnSearch = typeof state?.returnSearch === "string" ? state.returnSearch : "";
  const [page, setPage] = useState(1);
  const [selected, setSelected] = useState<number | null>(null);
  const loadHistory = useCallback((signal: AbortSignal) => adminMaintenanceHistoryApi.vehicle(id, page, signal), [id, page]);
  const loadDetails = useMemo(() => selected === null ? null
    : (signal: AbortSignal) => adminMaintenanceHistoryApi.order(id, selected, signal), [id, selected]);
  const history = useHistoryRequest(loadHistory);
  const details = useHistoryRequest(loadDetails);
  const vehicle = history.data?.vehicle;
  const meta = history.data?.meta;
  const orders: Column<HistoryOrder>[] = [
    { key: "order", header: "Phiếu sửa chữa", primary: true, render: order => <b>{order.repair_order_code}</b> },
    { key: "date", header: "Hoàn thành", render: order => date(order.completed_at) },
    { key: "status", header: "Trạng thái", render: order => <StatusBadge domain="repair" status={order.status}/> },
    { key: "cost", header: "Tổng hóa đơn", render: order => order.invoice ? cost(order.invoice.total_amount) : "Chưa có hóa đơn" },
    { key: "detail", header: "Chi tiết", render: order => <Button size="sm" onClick={() => setSelected(order.id)}>Xem phiếu</Button> },
  ];

  return <AdminPage title={vehicle ? "Lịch sử xe " + (vehicle.license_plate ?? "#" + vehicle.id) : "Lịch sử xe"}
    actions={<Link className={buttonClass({})} to={{ pathname: historyPath, search: returnSearch }}>Về danh sách</Link>}>
    {vehicle && <PaneSection title="Thông tin xe và khách hàng" icon="car">
      <InfoList items={[
        { label: "Hãng và dòng xe", value: [vehicle.brand, vehicle.model].filter(Boolean).join(" ") || unknown },
        { label: "VIN", value: vehicle.vin ?? unknown },
        { label: "Khách hàng", value: vehicle.customer?.full_name ?? unknown },
        { label: "Điện thoại", value: vehicle.customer?.phone ?? unknown },
        ...(vehicle.is_deleted ? [{ label: "Hồ sơ xe", value: "Đã xóa khỏi danh sách xe" }] : []),
      ]}/>
    </PaneSection>}
    <DataTable caption="Các lần bảo dưỡng" columns={orders} rows={history.data?.data ?? []} rowKey={order => order.id}
      loading={history.loading} error={history.error || undefined} onRetry={history.reload}
      footer={meta && <Pagination page={meta.current_page} totalPages={meta.last_page} totalItems={meta.total} pageSize={meta.per_page} onChange={setPage}/>}/>
    <Drawer open={selected !== null} onClose={() => setSelected(null)} title="Chi tiết lần bảo dưỡng" width="lg">
      {details.loading && <LoadingState compact/>}
      {details.error && <ErrorState compact description={details.error} onRetry={details.reload}/>}
      {details.data && <OrderDetail order={details.data.data}/>}
    </Drawer>
  </AdminPage>;
}

function OrderDetail({ order }: { order: HistoryOrderDetail }) {
  const missing = <p className="text-small text-cs-muted">Chưa có dữ liệu ghi nhận.</p>;
  const invoice = order.invoice;
  return <>
    <PaneSection title={order.repair_order_code} icon="clipboard">
      <InfoList items={[
        { label: "Trạng thái", value: <StatusBadge domain="repair" status={order.status}/> },
        { label: "Khách trên phiếu", value: order.customer?.full_name ?? unknown },
        { label: "Tiếp nhận", value: date(order.received_at) },
        { label: "Hoàn thành", value: date(order.completed_at) },
        { label: "Bàn giao", value: date(order.handed_over_at) },
        { label: "Số km lúc nhận", value: order.mileage_received ?? unknown },
      ]}/>
    </PaneSection>
    <PaneSection title="Dịch vụ và hạng mục" icon="wrench">
      {order.services.length > 0 && <p className="mb-3 text-small">{order.services.map(service => service.name).join(", ")}</p>}
      {order.work_items.length ? <ul className="space-y-2 text-small">{order.work_items.map(item => <li key={item.id} className="border-b border-cs-border pb-2">
        <b>{item.description}</b> <StatusBadge domain="workItem" status={item.status}/>
        <p className="text-cs-muted">Kỹ thuật viên trên hạng mục · {item.technician ?? unknown}</p>
        <p className="text-cs-muted">Bắt đầu · {date(item.started_at)} · Hoàn thành · {date(item.completed_at)} · Thời lượng · {duration(item.started_at, item.completed_at)}</p>
      </li>)}</ul> : missing}
    </PaneSection>
    <PaneSection title="Kỹ thuật viên được phân công cấp phiếu" icon="id-card">
      {order.assignments.length ? <ul className="space-y-2 text-small">{order.assignments.map(item => <li key={item.id}>
        <b>{item.technician ?? unknown}</b> · {date(item.assigned_at)} · {assignmentLabel[item.status] ?? item.status}
      </li>)}</ul> : missing}
    </PaneSection>
    <PaneSection title="Phụ tùng thực dùng" icon="box">
      {order.used_parts.length ? <ul className="space-y-2 text-small">{order.used_parts.map(item => <li key={item.id} className="flex flex-wrap justify-between gap-2">
        <span>{item.name ?? unknown} × {item.quantity} {item.unit}</span><span>{cost(item.unit_price)} / {item.unit ?? "đơn vị"}</span>
      </li>)}</ul> : missing}
    </PaneSection>
    <PaneSection title="Hóa đơn và chi phí" icon="receipt">
      {invoice ? <>
        <InfoList items={[
          { label: "Mã hóa đơn", value: invoice.invoice_code },
          { label: "Trạng thái", value: <StatusBadge domain="invoice" status={invoice.status}/> },
          ...((invoice.voucher_snapshot || invoice.voucher_code) ? [{
            label: "Voucher",
            value: invoice.voucher_snapshot?.name ?? invoice.voucher_snapshot?.code ?? invoice.voucher_code ?? "",
          }] : []),
          { label: "Tạm tính", value: cost(invoice.subtotal) },
          { label: "Giảm giá", value: cost(invoice.discount_amount) },
          { label: "Tổng tiền", value: <b>{cost(invoice.total_amount)}</b> },
        ]}/>
        <ul className="mt-3 space-y-2 border-t border-cs-border pt-3 text-small">{invoice.items.map(item => <li key={item.id} className="flex flex-wrap justify-between gap-2">
          <span>{item.description} × {item.quantity}</span><span>{cost(item.amount)}</span>
        </li>)}</ul>
      </> : <EmptyState compact title="Chưa có hóa đơn"/>}
    </PaneSection>
  </>;
}

const assignmentLabel: Record<string, string> = {
  ASSIGNED: "Đã phân công",
  IN_PROGRESS: "Đang thực hiện",
  COMPLETED: "Hoàn thành",
  CANCELLED: "Đã hủy",
};

