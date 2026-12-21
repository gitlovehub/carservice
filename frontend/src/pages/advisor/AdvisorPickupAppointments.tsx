import { useState } from "react";
import { Badge } from "../../components/ui/Badge";
import { Button, EmptyState, ErrorState, Field, Input, LoadingState, Modal, Pagination, SearchInput } from "../../components/ui";
import { useAppFeedback } from "../../components/ui/feedbackContext";
import { Icon } from "../../components/ui/Icon";
import {
  deletePickupSchedule, listPickupAppointments, savePickupSchedule, sendPickupReadyEmail,
  type WorkflowOrder,
} from "../../services/workflowService";
import { useAdminQuery } from "../admin/kit/useAdminQuery";
import { useDebounced } from "../admin/kit/useDebounced";
import { PreviewDrawer } from "./advisorListKit";
import { vehicleName } from "./advisorListFormat";
import { useNarrowDrawer } from "./useNarrowDrawer";
import "./advisorDashboard.css";

const PER_PAGE = 10;

type Dialog =
  | { kind: "schedule"; order: WorkflowOrder; mode: "add" | "edit" }
  | { kind: "view"; order: WorkflowOrder }
  | { kind: "contact"; order: WorkflowOrder }
  | null;

function localDate(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, "0")}-${String(date.getDate()).padStart(2, "0")}`;
}

function tomorrow(): string {
  const date = new Date();
  date.setDate(date.getDate() + 1);
  return localDate(date);
}

function displayDate(value?: string | null): string {
  if (!value) return "Chưa hẹn";
  const [year, month, day] = value.slice(0, 10).split("-");
  return `${day}/${month}/${year}`;
}

function displayDateTime(value?: string | null): string {
  return value ? new Date(value).toLocaleString("vi-VN", { dateStyle: "short", timeStyle: "short" }) : "Chưa gửi";
}

function phoneHref(phone?: string | null): string {
  return `tel:${(phone ?? "").replace(/[^\d+]/g, "")}`;
}

function scheduleExists(order: WorkflowOrder): boolean {
  return Boolean(order.pickup_scheduled_date && order.pickup_scheduled_time);
}

export default function AdvisorPickupAppointments() {
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [version, setVersion] = useState(0);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [dialog, setDialog] = useState<Dialog>(null);
  const [date, setDate] = useState(tomorrow());
  const [time, setTime] = useState("08:00");
  const [working, setWorking] = useState(false);
  const { confirm, notify } = useAppFeedback();
  const term = useDebounced(search.trim(), 350);
  const query = { page, search: term, perPage: PER_PAGE };
  const list = useAdminQuery(`pickup-appointments:${JSON.stringify(query)}#${version}`, signal => listPickupAppointments(query, signal));
  const result = list.data ?? list.stale;
  const rows = result?.data ?? [];
  const activeOrder = rows.find(order => order.id === selectedId) ?? rows[0] ?? null;
  const drawer = useNarrowDrawer();

  const refresh = () => setVersion(current => current + 1);
  const openOrder = (order: WorkflowOrder) => {
    setSelectedId(order.id);
    drawer.show();
  };
  const openSchedule = (order: WorkflowOrder, mode: "add" | "edit") => {
    setDate(order.pickup_scheduled_date || tomorrow());
    setTime(order.pickup_scheduled_time?.slice(0, 5) || "08:00");
    setDialog({ kind: "schedule", order, mode });
  };

  async function saveSchedule() {
    if (dialog?.kind !== "schedule") return;
    setWorking(true);
    try {
      await savePickupSchedule(dialog.order.id, date, time);
      notify(dialog.mode === "add" ? "Đã thêm lịch hẹn nhận xe." : "Đã cập nhật lịch hẹn nhận xe.", "success");
      setDialog(null);
      refresh();
    } catch (error) {
      notify(error instanceof Error ? error.message : "Không lưu được lịch hẹn nhận xe.", "error");
    } finally {
      setWorking(false);
    }
  }

  async function removeSchedule(order: WorkflowOrder) {
    if (!await confirm({
      title: "Xóa lịch hẹn nhận xe?",
      reference: order.repair_order_code,
      description: "Chỉ xóa ngày giờ hẹn nhận xe; phiếu sửa chữa và thông tin khách hàng vẫn được giữ nguyên.",
      confirmText: "Xóa lịch hẹn",
      variant: "danger",
    })) return;

    setWorking(true);
    try {
      const result = await deletePickupSchedule(order.id);
      notify(result.message, "success");
      refresh();
    } catch (error) {
      notify(error instanceof Error ? error.message : "Không xóa được lịch hẹn.", "error");
    } finally {
      setWorking(false);
    }
  }

  async function sendEmail(order: WorkflowOrder) {
    setWorking(true);
    try {
      const result = await sendPickupReadyEmail(order.id);
      notify(result.message, "success");
      setDialog(null);
      refresh();
    } catch (error) {
      notify(error instanceof Error ? error.message : "Không gửi được email thông báo.", "error");
    } finally {
      setWorking(false);
    }
  }

  const selectedOrder = dialog?.order;
  const searchOrders = (value: string) => {
    setSearch(value);
    setPage(1);
    setSelectedId(null);
    drawer.close();
  };

  return <main className="page-container adv-theme space-y-5">
    <h1 className="sr-only">Lịch hẹn trả xe</h1>
    <div className="adv-ro-layout">
      <section className="adv-card adv-ro-list" aria-label="Danh sách lịch hẹn trả xe">
        <header className="adv-ro-list-head flex items-center justify-between gap-3">
          <h2>Xe chờ khách đến nhận</h2>
          {result && <span className="rounded-full bg-[#f2cf86] px-2.5 py-0.5 text-small font-bold text-[#1e1810]">{result.total}</span>}
        </header>
        <div className="p-4">
          <SearchInput value={search} onChange={searchOrders}
            placeholder="Mã phiếu, biển số, tên hoặc SĐT…" className="adv-ro-search"/>
        </div>
        <div className="flex-1 space-y-2.5 px-4 pb-4">
          {list.loading && !result ? <LoadingState compact label="Đang tải danh sách xe…"/>
            : list.error ? <ErrorState compact description={list.error} onRetry={list.reload}/>
            : !rows.length ? <EmptyState compact icon="car" title={term ? "Không tìm thấy xe phù hợp" : "Chưa có xe chờ nhận"}
              description="Xe xuất hiện sau khi hoàn tất sửa chữa, thanh toán và biên bản trả xe nếu cần."/>
            : rows.map(order => {
              const hasSchedule = scheduleExists(order);
              return <button key={order.id} type="button" className="adv-appt adv-ro-item"
                aria-current={order.id === activeOrder?.id} onClick={() => openOrder(order)}>
                <span className="min-w-0 space-y-1.5">
                  <span className="flex flex-wrap items-center gap-2">
                    <b className="text-small tracking-wide text-cs-text">{order.repair_order_code || `Phiếu #${order.id}`}</b>
                    <Badge tone={hasSchedule ? "info" : "warning"}>{hasSchedule ? "Đã hẹn nhận xe" : "Chưa có lịch hẹn"}</Badge>
                  </span>
                  <span className="block truncate text-small text-cs-text">{order.customer?.full_name || "Chưa có tên khách"}</span>
                  <span className="block truncate text-caption text-cs-text-2">
                    {vehicleName(order.vehicle)} · {order.vehicle?.license_plate || "Chưa có biển số"}
                  </span>
                  <span className="block text-caption text-cs-muted">
                    {hasSchedule
                      ? `Hẹn nhận: ${displayDate(order.pickup_scheduled_date)} · ${order.pickup_scheduled_time?.slice(0, 5)}`
                      : order.customer?.phone || "Chưa có số điện thoại"}
                  </span>
                </span>
                <Icon name="chevron-right" size={18} className="shrink-0 text-cs-muted"/>
              </button>;
            })}
        </div>
        {result && result.last_page > 1 && <div className="border-t border-cs-border px-4 py-3">
          <Pagination page={result.current_page} totalPages={result.last_page} totalItems={result.total}
            pageSize={PER_PAGE} onChange={nextPage => { setPage(nextPage); setSelectedId(null); drawer.close(); }}
            disabled={list.loading}/>
        </div>}
      </section>

      <div className="adv-ro-preview">
        {activeOrder
          ? <PickupPreview order={activeOrder} working={working}
            onSchedule={() => openSchedule(activeOrder, scheduleExists(activeOrder) ? "edit" : "add")}
            onRemove={() => void removeSchedule(activeOrder)}
            onView={() => setDialog({ kind: "view", order: activeOrder })}
            onContact={() => setDialog({ kind: "contact", order: activeOrder })}/>
          : <section className="adv-card grid min-h-[320px] place-items-center p-8 text-center text-small text-cs-muted">Chọn một xe để xem lịch trả xe.</section>}
      </div>
      {activeOrder && <PreviewDrawer open={drawer.open} onClose={drawer.close} title="Lịch hẹn trả xe">
        <PickupPreview order={activeOrder} working={working}
          onSchedule={() => openSchedule(activeOrder, scheduleExists(activeOrder) ? "edit" : "add")}
          onRemove={() => void removeSchedule(activeOrder)}
          onView={() => setDialog({ kind: "view", order: activeOrder })}
          onContact={() => setDialog({ kind: "contact", order: activeOrder })}/>
      </PreviewDrawer>}
    </div>

    {dialog?.kind === "schedule" && <Modal open onClose={() => setDialog(null)} dismissible={!working}
      title={dialog.mode === "add" ? "Thêm lịch hẹn trả xe" : "Sửa lịch hẹn trả xe"}
      description={`${dialog.order.repair_order_code} · ${dialog.order.customer?.full_name || "Khách hàng"}`}
      footer={<><Button variant="outline" disabled={working} onClick={() => setDialog(null)}>Hủy</Button>
        <Button variant="primary" icon="check" loading={working} onClick={() => void saveSchedule()}>Lưu lịch hẹn</Button></>}>
      <div className="grid gap-4 sm:grid-cols-2">
        <Field label="Ngày khách đến nhận xe" required>
          <Input type="date" min={localDate(new Date())} value={date} onChange={event => setDate(event.target.value)} required/>
        </Field>
        <Field label="Giờ khách đến nhận xe" required>
          <Input type="time" value={time} onChange={event => setTime(event.target.value)} required/>
        </Field>
      </div>
    </Modal>}

    {dialog?.kind === "view" && selectedOrder && <Modal open onClose={() => setDialog(null)} size="md"
      title="Thông tin lịch trả xe" description={selectedOrder.repair_order_code}>
      <dl className="grid gap-3 text-small sm:grid-cols-2">
        <div><dt className="text-cs-muted">Khách hàng</dt><dd className="font-semibold text-cs-text">{selectedOrder.customer?.full_name || "—"}</dd></div>
        <div><dt className="text-cs-muted">Số điện thoại</dt><dd className="font-semibold text-cs-text">{selectedOrder.customer?.phone || "—"}</dd></div>
        <div><dt className="text-cs-muted">Xe</dt><dd className="font-semibold text-cs-text">{vehicleName(selectedOrder.vehicle)}</dd></div>
        <div><dt className="text-cs-muted">Phiên bản</dt><dd className="font-semibold text-cs-text">{selectedOrder.vehicle?.trim?.name || "—"}</dd></div>
        <div><dt className="text-cs-muted">Biển số</dt><dd className="font-semibold text-cs-text">{selectedOrder.vehicle?.license_plate || "—"}</dd></div>
        <div><dt className="text-cs-muted">Lịch nhận xe</dt><dd className="font-semibold text-cs-text">
          {scheduleExists(selectedOrder) ? `${displayDate(selectedOrder.pickup_scheduled_date)} lúc ${selectedOrder.pickup_scheduled_time?.slice(0, 5)}` : "Chưa thêm lịch"}
        </dd></div>
      </dl>
    </Modal>}

    {dialog?.kind === "contact" && selectedOrder && <Modal open onClose={() => setDialog(null)} dismissible={!working}
      title="Liên hệ khách nhận xe" description={`${selectedOrder.customer?.full_name || "Khách hàng"} · ${selectedOrder.repair_order_code}`}
      footer={<Button variant="outline" onClick={() => setDialog(null)}>Đóng</Button>}>
      <div className="space-y-4">
        <p className="text-small text-cs-text-2">
          {scheduleExists(selectedOrder)
            ? `Lịch nhận xe: ${displayDate(selectedOrder.pickup_scheduled_date)} lúc ${selectedOrder.pickup_scheduled_time?.slice(0, 5)}.`
            : "Chưa có lịch nhận xe. Hãy thêm lịch trước khi gửi email."}
        </p>
        <div className="flex flex-wrap gap-2">
          <Button variant="primary" icon="mail" loading={working}
            disabled={!scheduleExists(selectedOrder) || !selectedOrder.customer_confirmation_email}
            onClick={() => void sendEmail(selectedOrder)}>
            {selectedOrder.pickup_email_sent_at ? "Gửi lại email" : "Gửi email"}
          </Button>
          {selectedOrder.customer?.phone
            ? <a href={phoneHref(selectedOrder.customer.phone)} className="inline-flex min-h-10 items-center gap-2 rounded-lg border border-cs-border px-3 text-small font-semibold text-cs-text hover:bg-cs-hover">
              <Icon name="phone" size={16}/>Gọi {selectedOrder.customer.phone}
            </a>
            : <Button variant="outline" icon="phone" disabled>Chưa có số điện thoại</Button>}
        </div>
        {!selectedOrder.customer_confirmation_email && <p className="text-caption text-warning-fg">Khách chưa có email đã xác minh để nhận thông báo.</p>}
        {selectedOrder.pickup_email_sent_at && <p className="text-caption text-cs-muted">Email gần nhất gửi lúc {displayDateTime(selectedOrder.pickup_email_sent_at)}.</p>}
      </div>
    </Modal>}
  </main>;
}

function PickupPreview({
  order, working, onSchedule, onRemove, onView, onContact,
}: {
  order: WorkflowOrder;
  working: boolean;
  onSchedule: () => void;
  onRemove: () => void;
  onView: () => void;
  onContact: () => void;
}) {
  const hasSchedule = scheduleExists(order);
  return <section className="adv-card adv-ro-detail" aria-label={`Lịch trả xe ${order.repair_order_code}`}>
    <header className="flex flex-wrap items-start justify-between gap-3">
      <div className="min-w-0">
        <p className="text-caption font-semibold uppercase tracking-wide text-cs-muted">Phiếu sửa chữa</p>
        <h2 className="mt-1 break-words text-xl font-bold text-cs-text">{order.repair_order_code || `Phiếu #${order.id}`}</h2>
      </div>
      <Badge tone={hasSchedule ? "info" : "warning"}>{hasSchedule ? "Đã hẹn nhận xe" : "Chưa có lịch hẹn"}</Badge>
    </header>

    <div className="adv-ro-vehicle">
      <div className="min-w-0">
        <p className="text-caption font-semibold uppercase tracking-wide text-cs-muted">Khách hàng</p>
        <p className="mt-1 truncate font-semibold text-cs-text">{order.customer?.full_name || "Chưa có tên khách"}</p>
        <p className="mt-0.5 text-small text-cs-text-2">{order.customer?.phone || "Chưa có số điện thoại"}</p>
      </div>
      <div className="min-w-0">
        <p className="text-caption font-semibold uppercase tracking-wide text-cs-muted">Xe</p>
        <p className="mt-1 truncate font-semibold text-cs-text">{vehicleName(order.vehicle)}</p>
        <p className="mt-0.5 text-small text-cs-text-2">Biển số {order.vehicle?.license_plate || "chưa cập nhật"}</p>
      </div>
      <div className="min-w-0">
        <p className="text-caption font-semibold uppercase tracking-wide text-cs-muted">Phiên bản</p>
        <p className="mt-1 truncate font-semibold text-cs-text">{order.vehicle?.trim?.name || "—"}</p>
      </div>
    </div>

    <dl className="grid gap-3 sm:grid-cols-2">
      <div className="rounded-xl border border-cs-border bg-cs-surface-2 p-4">
        <dt className="text-caption font-semibold uppercase tracking-wide text-cs-muted">Lịch khách đến nhận</dt>
        <dd className="mt-1 font-semibold text-cs-text">
          {hasSchedule ? `${displayDate(order.pickup_scheduled_date)} lúc ${order.pickup_scheduled_time?.slice(0, 5)}` : "Chưa thêm lịch"}
        </dd>
      </div>
      <div className="rounded-xl border border-cs-border bg-cs-surface-2 p-4">
        <dt className="text-caption font-semibold uppercase tracking-wide text-cs-muted">Email thông báo</dt>
        <dd className="mt-1 break-words font-semibold text-cs-text">
          {order.pickup_email_sent_at ? `Đã gửi ${displayDateTime(order.pickup_email_sent_at)}` : "Chưa gửi"}
        </dd>
      </div>
    </dl>

    <div className="space-y-3 border-t border-cs-border pt-4">
      <h3 className="font-semibold text-cs-text">Thao tác</h3>
      <div className="flex flex-wrap gap-2">
        <Button size="sm" variant="primary" icon={hasSchedule ? "edit" : "plus"} onClick={onSchedule}>
          {hasSchedule ? "Sửa lịch hẹn" : "Thêm lịch hẹn"}
        </Button>
        <Button size="sm" variant="outline" icon="trash" tone="danger" disabled={!hasSchedule || working} onClick={onRemove}>Xóa lịch</Button>
        <Button size="sm" variant="outline" icon="eye" onClick={onView}>Xem chi tiết</Button>
        <Button size="sm" variant="secondary" icon="phone" onClick={onContact}>Liên hệ khách</Button>
      </div>
      {!order.customer_confirmation_email && <p className="text-caption text-warning-fg">Khách chưa có email đã xác minh để nhận thông báo.</p>}
    </div>
  </section>;
}
