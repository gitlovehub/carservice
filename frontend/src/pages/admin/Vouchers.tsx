import { useMemo, useState, type FormEvent } from "react";
import { Button, DataTable, EmptyState, IconButton, Modal, Pagination, SearchInput, type Column } from "../../components/ui";
import { FieldError } from "../../components/ui/Field";
import { useAppFeedback } from "../../components/ui/feedbackContext";
import { useFieldErrors, type FieldErrors } from "../../components/ui/useFieldErrors";
import { formatVnd } from "../../services/workflowService";
import { voucherAdminApi, type Voucher, type VoucherPayload } from "../../services/voucherService";
import { AdminPage, ClearFilters, FilterSelect, Panel, Toolbar } from "./kit/AdminKit";
import { useAdminQuery } from "./kit/useAdminQuery";
import { useDebounced } from "./kit/useDebounced";

type VoucherForm = {
  code: string;
  name: string;
  description: string;
  discount_type: "PERCENT" | "FIXED";
  discount_value: string;
  max_discount_amount: string;
  min_order_amount: string;
  usage_limit: string;
  starts_at: string;
  expires_at: string;
  status: "ACTIVE" | "INACTIVE";
};

const emptyForm = (): VoucherForm => ({
  code: "",
  name: "",
  description: "",
  discount_type: "PERCENT",
  discount_value: "",
  max_discount_amount: "",
  min_order_amount: "0",
  usage_limit: "",
  starts_at: "",
  expires_at: "",
  status: "ACTIVE",
});

const localDateTime = (value: string | null) => {
  if (!value) return "";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "";
  const local = new Date(date.getTime() - date.getTimezoneOffset() * 60_000);
  return local.toISOString().slice(0, 16);
};

const utcDateTime = (value: string) => value ? new Date(value).toISOString() : null;
const occupancy = (voucher: Voucher) => voucher.held_count + voucher.consumed_count;
const dateLabel = (value: string | null) => value ? new Date(value).toLocaleString("vi-VN") : "Không giới hạn";
const statusClass = (active: boolean) => active
  ? "bg-success-soft text-success-fg"
  : "bg-cs-surface-2 text-cs-muted";

function discountLabel(voucher: Voucher) {
  if (voucher.discount_type === "PERCENT") {
    const cap = voucher.max_discount_amount === null ? "" : ` · tối đa ${formatVnd(voucher.max_discount_amount)}`;
    return `${Number(voucher.discount_value)}%${cap}`;
  }
  return formatVnd(voucher.discount_value);
}

function voucherToForm(voucher: Voucher): VoucherForm {
  return {
    code: voucher.code,
    name: voucher.name,
    description: voucher.description ?? "",
    discount_type: voucher.discount_type,
    discount_value: voucher.discount_value,
    max_discount_amount: voucher.max_discount_amount ?? "",
    min_order_amount: voucher.min_order_amount,
    usage_limit: voucher.usage_limit === null ? "" : String(voucher.usage_limit),
    starts_at: localDateTime(voucher.starts_at),
    expires_at: localDateTime(voucher.expires_at),
    status: voucher.status,
  };
}

export default function Vouchers() {
  const { notify } = useAppFeedback();
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState<"all" | "ACTIVE" | "INACTIVE">("all");
  const [page, setPage] = useState(1);
  const [form, setForm] = useState<VoucherForm | null>(null);
  const [editing, setEditing] = useState<Voucher | null>(null);
  const [deleting, setDeleting] = useState<Voucher | null>(null);
  const [saving, setSaving] = useState(false);
  const [changingStatus, setChangingStatus] = useState<number | null>(null);
  const fieldErrors = useFieldErrors();
  const term = useDebounced(search.trim());
  const filters = { page, per_page: 20, status: status === "all" ? undefined : status, search: term };
  const list = useAdminQuery(`vouchers:${JSON.stringify(filters)}`, signal => voucherAdminApi.index(filters, signal));
  const result = list.data ?? list.stale;
  const startNew = () => {
    fieldErrors.reset();
    setEditing(null);
    setForm(emptyForm());
  };
  const startEdit = (voucher: Voucher) => {
    fieldErrors.reset();
    setEditing(voucher);
    setForm(voucherToForm(voucher));
  };
  const closeForm = () => {
    if (saving) return;
    setForm(null);
    setEditing(null);
    fieldErrors.reset();
  };

  const columns: Column<Voucher>[] = [
    { key: "code", header: "Mã voucher", primary: true, render: voucher => <span className="block min-w-0"><b className="block truncate font-mono text-cs-accent-text">{voucher.code}</b><span className="block truncate text-caption text-cs-muted">{voucher.name}</span></span> },
    { key: "discount", header: "Mức giảm", render: voucher => <span className="whitespace-nowrap">{discountLabel(voucher)}</span> },
    { key: "validity", header: "Hiệu lực", hideOnMobile: true, render: voucher => <span className="block text-caption"><span className="block">Từ: {dateLabel(voucher.starts_at)}</span><span className="block text-cs-muted">Đến: {dateLabel(voucher.expires_at)}</span></span> },
    { key: "held", header: "Đang giữ", align: "right", render: voucher => <span className="tabular-nums">{voucher.held_count}</span> },
    { key: "used", header: "Đã dùng", align: "right", render: voucher => <span className="tabular-nums">{voucher.consumed_count}</span> },
    { key: "status", header: "Trạng thái", align: "right", render: voucher => <span className={`inline-flex rounded-full px-2.5 py-1 text-caption font-semibold ${statusClass(voucher.status === "ACTIVE")}`}>{voucher.status === "ACTIVE" ? "Đang áp dụng" : "Ngừng áp dụng"}</span> },
  ];

  const save = async (event: FormEvent) => {
    event.preventDefault();
    if (!form) return;
    const problems: FieldErrors = {};
    const code = form.code.trim().toUpperCase();
    if (!code) problems.code = "Vui lòng nhập mã voucher.";
    else if (!/^[A-Z0-9_-]{1,30}$/.test(code)) problems.code = "Mã chỉ gồm chữ A–Z, số, dấu gạch dưới hoặc gạch ngang (tối đa 30 ký tự).";
    if (!form.name.trim()) problems.name = "Vui lòng nhập tên voucher.";
    if (!Number.isFinite(Number(form.discount_value)) || Number(form.discount_value) <= 0) problems.discount_value = "Giá trị giảm phải lớn hơn 0.";
    if (form.max_discount_amount && (!Number.isFinite(Number(form.max_discount_amount)) || Number(form.max_discount_amount) < 0)) problems.max_discount_amount = "Mức giảm tối đa không hợp lệ.";
    if (!Number.isFinite(Number(form.min_order_amount)) || Number(form.min_order_amount) < 0) problems.min_order_amount = "Giá trị đơn tối thiểu không hợp lệ.";
    if (form.usage_limit && (!Number.isSafeInteger(Number(form.usage_limit)) || Number(form.usage_limit) < (editing ? occupancy(editing) : 0))) {
      problems.usage_limit = `Giới hạn lượt phải là số nguyên và không nhỏ hơn ${editing ? occupancy(editing) : 0} lượt đang chiếm.`;
    }
    if (form.starts_at && form.expires_at && new Date(form.expires_at) <= new Date(form.starts_at)) {
      problems.expires_at = "Thời điểm kết thúc phải sau thời điểm bắt đầu.";
    }
    if (fieldErrors.show(problems)) return;

    const payload: VoucherPayload = {
      code,
      name: form.name.trim(),
      description: form.description.trim() || null,
      discount_type: form.discount_type,
      discount_value: Number(form.discount_value),
      max_discount_amount: form.discount_type === "PERCENT" && form.max_discount_amount ? Number(form.max_discount_amount) : null,
      min_order_amount: Number(form.min_order_amount),
      usage_limit: form.usage_limit ? Number(form.usage_limit) : null,
      starts_at: utcDateTime(form.starts_at),
      expires_at: utcDateTime(form.expires_at),
      status: form.status,
    };

    setSaving(true);
    try {
      const response = editing
        ? await voucherAdminApi.update(editing.id, payload)
        : await voucherAdminApi.store(payload);
      notify(response.message, "success");
      setForm(null);
      setEditing(null);
      list.reload();
    } catch (error) {
      fieldErrors.showApi(error, {
        code: "code",
        name: "name",
        description: "description",
        discount_type: "discount_type",
        discount_value: "discount_value",
        max_discount_amount: "max_discount_amount",
        min_order_amount: "min_order_amount",
        usage_limit: "usage_limit",
        starts_at: "starts_at",
        expires_at: "expires_at",
        status: "status",
      });
    } finally {
      setSaving(false);
    }
  };

  const deactivate = async (voucher: Voucher) => {
    setChangingStatus(voucher.id);
    try {
      notify((await voucherAdminApi.update(voucher.id, { status: "INACTIVE" })).message, "success");
      list.reload();
    } catch (error) {
      fieldErrors.showApi(error);
    } finally {
      setChangingStatus(null);
    }
  };

  const remove = async () => {
    if (!deleting) return;
    setChangingStatus(deleting.id);
    try {
      notify((await voucherAdminApi.destroy(deleting.id)).message, "success");
      setDeleting(null);
      list.reload();
    } catch (error) {
      fieldErrors.showApi(error);
    } finally {
      setChangingStatus(null);
    }
  };

  const activeFilters = search !== "" || status !== "all";
  const summary = useMemo(() => result ? `${result.total} voucher` : undefined, [result]);
  const field = (key: keyof VoucherForm, label: string, type = "text", options?: { step?: string; min?: string; max?: string }) => (
    <label className="block min-w-0 text-small font-medium text-cs-text-2">
      {label}
      <input
        type={type}
        step={options?.step}
        min={options?.min}
        max={options?.max}
        className={`mt-1.5 min-h-11 w-full rounded-control border bg-cs-surface px-3 text-cs-text outline-none focus:border-cs-accent ${fieldErrors.errors[key] ? "border-danger" : "border-cs-border"}`}
        aria-invalid={!!fieldErrors.errors[key] || undefined}
        value={form?.[key] ?? ""}
        onChange={event => {
          setForm(previous => previous ? { ...previous, [key]: event.target.value } : previous);
          fieldErrors.clear(key);
        }}
      />
      <FieldError className="mt-1">{fieldErrors.errors[key]}</FieldError>
    </label>
  );

  return <AdminPage title="Khuyến mãi" description="Tạo và quản lý voucher; các báo giá đã gửi giữ nguyên snapshot lịch sử."
    actions={<Button variant="primary" icon="plus" onClick={startNew}>Tạo voucher</Button>}>
    <Panel title="Danh sách voucher" subtitle="Lượt đang giữ và đã dùng được tính theo dữ liệu backend.">
      <Toolbar>
        <SearchInput value={search} onChange={value => { setSearch(value); setPage(1); }} placeholder="Tìm mã hoặc tên voucher…"/>
        <FilterSelect label="Trạng thái voucher" value={status} onChange={value => { setStatus(value as typeof status); setPage(1); }}
          options={[
            { value: "all", label: "Tất cả trạng thái" },
            { value: "ACTIVE", label: "Đang áp dụng" },
            { value: "INACTIVE", label: "Ngừng áp dụng" },
          ]}/>
        <ClearFilters active={activeFilters} onClear={() => { setSearch(""); setStatus("all"); setPage(1); }}/>
      </Toolbar>
      {summary && <p className="mb-3 text-caption text-cs-muted">{summary}</p>}
      <DataTable
        caption="Danh sách voucher"
        columns={columns}
        rows={result?.data ?? []}
        rowKey={voucher => voucher.id}
        loading={list.loading}
        error={list.error || undefined}
        onRetry={list.reload}
        empty={<EmptyState icon="tag" title="Chưa có voucher" description="Tạo voucher mới hoặc thử thay đổi bộ lọc."/>}
        actions={voucher => {
          const used = occupancy(voucher) > 0;
          return <>
            <IconButton icon="edit" label={`Sửa ${voucher.code}`} size="sm" onClick={() => startEdit(voucher)}/>
            {used
              ? voucher.status === "ACTIVE"
                ? <Button size="sm" variant="outline" loading={changingStatus === voucher.id} onClick={() => void deactivate(voucher)}>Ngừng áp dụng</Button>
                : <span className="px-2 text-caption text-cs-muted">Đã ngừng</span>
              : <IconButton icon="trash" label={`Xóa ${voucher.code}`} size="sm" tone="danger" onClick={() => setDeleting(voucher)}/>}
          </>;
        }}
        footer={result && <Pagination page={result.current_page} totalPages={result.last_page} totalItems={result.total} pageSize={result.per_page} disabled={list.loading} onChange={setPage}/>}
      />
    </Panel>

    <Modal open={!!form} onClose={closeForm} title={editing ? `Sửa voucher ${editing.code}` : "Tạo voucher"} size="lg" dismissible={!saving}
      footer={<><Button variant="secondary" disabled={saving} onClick={closeForm}>Huỷ</Button><Button type="submit" form="voucher-form" variant="primary" icon="check" loading={saving} loadingText="Đang lưu…">Lưu voucher</Button></>}>
      {form && <form id="voucher-form" noValidate onSubmit={event => void save(event)} className="grid gap-4 sm:grid-cols-2">
        {editing && <p className="rounded-control bg-cs-surface-2 p-3 text-caption text-cs-muted sm:col-span-2">
          Theo quy tắc R13, các trường voucher vẫn chỉnh sửa được. Mọi báo giá đã gửi giữ snapshot cũ; giới hạn lượt không được thấp hơn số lượt đang chiếm ({occupancy(editing)}).
        </p>}
        {field("code", "Mã voucher")}
        {field("name", "Tên voucher")}
        {field("description", "Mô tả (tuỳ chọn)")}
        <label className="block text-small font-medium text-cs-text-2">Loại giảm
          <select className="mt-1.5 min-h-11 w-full rounded-control border border-cs-border bg-cs-surface px-3 text-cs-text" value={form.discount_type}
            aria-invalid={!!fieldErrors.errors.discount_type || undefined}
            onChange={event => { setForm({ ...form, discount_type: event.target.value as VoucherForm["discount_type"] }); fieldErrors.clear("discount_type"); }}>
            <option value="PERCENT">Phần trăm</option><option value="FIXED">Số tiền cố định</option>
          </select>
          <FieldError className="mt-1">{fieldErrors.errors.discount_type}</FieldError>
        </label>
        {field("discount_value", form.discount_type === "PERCENT" ? "Giá trị giảm (%)" : "Giá trị giảm (₫)", "number", { min: "0.01", step: "0.01" })}
        {form.discount_type === "PERCENT" && field("max_discount_amount", "Mức giảm tối đa (₫, tuỳ chọn)", "number", { min: "0", step: "0.01" })}
        {field("min_order_amount", "Đơn tối thiểu (₫)", "number", { min: "0", step: "0.01" })}
        <div>
          {field("usage_limit", "Giới hạn lượt (để trống = không giới hạn)", "number", { min: String(editing ? occupancy(editing) : 0), step: "1" })}
          {editing && <p className="mt-1 text-caption text-cs-muted">Đang chiếm: {occupancy(editing)} lượt (giữ {editing.held_count}, đã dùng {editing.consumed_count}).</p>}
        </div>
        {field("starts_at", "Bắt đầu (để trống = không giới hạn)", "datetime-local")}
        {field("expires_at", "Kết thúc (để trống = không giới hạn)", "datetime-local")}
        <label className="block text-small font-medium text-cs-text-2">Trạng thái
          <select className="mt-1.5 min-h-11 w-full rounded-control border border-cs-border bg-cs-surface px-3 text-cs-text" value={form.status}
            aria-invalid={!!fieldErrors.errors.status || undefined}
            onChange={event => { setForm({ ...form, status: event.target.value as VoucherForm["status"] }); fieldErrors.clear("status"); }}>
            <option value="ACTIVE">Đang áp dụng</option><option value="INACTIVE">Ngừng áp dụng</option>
          </select>
          <FieldError className="mt-1">{fieldErrors.errors.status}</FieldError>
        </label>
      </form>}
    </Modal>

    <Modal open={!!deleting} onClose={() => setDeleting(null)} title="Xác nhận xoá voucher" size="sm" dismissible={changingStatus === null}
      footer={<><Button variant="secondary" disabled={changingStatus !== null} onClick={() => setDeleting(null)}>Huỷ</Button><Button variant="danger" icon="trash" loading={!!deleting && changingStatus === deleting.id} onClick={() => void remove()}>Xóa voucher</Button></>}>
      <p className="text-small text-cs-text">Bạn có chắc muốn xoá voucher <b>{deleting?.code}</b>? Nếu dữ liệu đã được tham chiếu, backend sẽ chuyển voucher sang ngừng áp dụng để giữ lịch sử.</p>
    </Modal>
  </AdminPage>;
}
