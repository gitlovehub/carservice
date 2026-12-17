import { useEffect, useState } from "react";
import { Button, LoadingState } from "../../components/ui";
import { formatVnd } from "../../services/workflowService";
import { voucherAdvisorApi, type AdvisorVoucher } from "../../services/voucherService";
import { input, Notice } from "./WorkflowUI";
import { errorText } from "./workflowFormat";

function discountLabel(voucher: AdvisorVoucher) {
  const amount = voucher.discount_type === "PERCENT"
    ? `${Number(voucher.discount_value)}%${voucher.max_discount_amount === null ? "" : `, tối đa ${formatVnd(voucher.max_discount_amount)}`}`
    : formatVnd(voucher.discount_value);
  const minimum = Number(voucher.min_order_amount) > 0 ? ` · đơn từ ${formatVnd(voucher.min_order_amount)}` : "";
  return `${voucher.code} — ${voucher.name} · giảm ${amount}${minimum}`;
}

export function VoucherPicker({ value, onChange, disabled, unavailableLabel }: {
  value: number | null;
  onChange: (id: number | null) => void;
  disabled?: boolean;
  unavailableLabel?: string;
}) {
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState<{ attempt: number; vouchers?: AdvisorVoucher[]; error?: string }>({ attempt: -1 });

  useEffect(() => {
    const controller = new AbortController();
    voucherAdvisorApi.index(controller.signal)
      .then(vouchers => setResult({ attempt, vouchers }))
      .catch(reason => {
        if (!controller.signal.aborted) setResult({ attempt, error: errorText(reason) });
      });
    return () => controller.abort();
  }, [attempt]);

  const loading = result.attempt !== attempt;
  const error = loading ? "" : result.error ?? "";
  const vouchers = loading || error ? [] : result.vouchers ?? [];

  if (loading) return <div className="rounded-control border border-cs-border px-3"><LoadingState compact label="Đang tải voucher…"/></div>;
  if (error) return <div className="space-y-2">
    <Notice tone="error">{error}</Notice>
    <Button size="sm" variant="outline" icon="refresh" onClick={() => setAttempt(current => current + 1)}>Thử lại</Button>
  </div>;

  return <select className={input} value={value ?? ""} disabled={disabled} onChange={event => onChange(event.target.value ? Number(event.target.value) : null)}>
    <option value="">Không dùng voucher</option>
    {value !== null && !vouchers.some(voucher => voucher.id === value) && <option value={value}>{unavailableLabel || `Voucher đã chọn (#${value}) không còn khả dụng`}</option>}
    {vouchers.map(voucher => <option key={voucher.id} value={voucher.id}>{discountLabel(voucher)}</option>)}
  </select>;
}
