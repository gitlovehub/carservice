import type { ShellArea } from "./ShellContext";
export type ShellNavItem = {
  label: string;
  path: string;
  icon: "home" | "calendar" | "car" | "clipboard" | "users" | "wrench" |
    "settings" | "box" | "chart" | "shield" | "receipt" | "clock" |
    "dashboard" | "layers" | "star" | "id-card" | "history" | "store" | "invoice" | "tag" | "dollar";
  description?: string;
  /** Nhóm nghiệp vụ trên sidebar (Advisor/Admin). */
  group?: string;
  /** Trang khung chưa có API: vẫn truy cập được nhưng gắn nhãn "Sắp có" để không gây hiểu nhầm. */
  soon?: boolean;
};

// Chỉ điều hướng đến route đã có. Thứ tự trong mảng = thứ tự hiển thị; nhóm liền nhau.
export const shellNavigation: Record<ShellArea, ShellNavItem[]> = {
  customer: [
    { label: "Đặt lịch", path: "/customer/booking", icon: "calendar" },
    { label: "Lịch hẹn", path: "/customer/appointments", icon: "clipboard" },
    { label: "Xe của tôi", path: "/customer/cars", icon: "car" },
    { label: "Tiến độ xe", path: "/repair-status", icon: "wrench" },
    { label: "Báo giá", path: "/quotation", icon: "dollar" },
    { label: "Lịch sử", path: "/customer/service-history", icon: "clock" },
  ],
  advisor: [
    { label: "Tổng quan", path: "/advisor", icon: "home", group: "Điều hành" },
    { label: "Lịch hẹn", path: "/advisor/appointments", icon: "calendar", group: "Điều hành" },
    { label: "Tiếp nhận xe", path: "/advisor/reception", icon: "car", group: "Điều hành" },
    // Mọi biên bản nhận / trả xe ở một chỗ (PO 18/11/2026).
    { label: "Biên bản giao nhận", path: "/advisor/handovers", icon: "shield", group: "Điều hành" },
    // Nhóm + thứ tự theo mockup PO 17/11/2026. "Đặt lịch hộ" không còn trong menu: mở từ Lịch hẹn ("Tạo lịch hẹn") hoặc Khách hàng.
    { label: "Phiếu sửa chữa", path: "/advisor/service-orders", icon: "clipboard", group: "Quản lý sửa chữa" },
    { label: "Báo giá & phê duyệt", path: "/advisor/quotations", icon: "receipt", group: "Quản lý sửa chữa" },
    { label: "Tiến độ sửa chữa", path: "/advisor/repair-progress", icon: "wrench", group: "Quản lý sửa chữa" },
    { label: "Phụ tùng chờ xử lý", path: "/advisor/parts", icon: "box", group: "Quản lý sửa chữa" },
    { label: "Kiểm tra & bàn giao", path: "/advisor/delivery", icon: "users", group: "Thanh toán & bàn giao" },
    { label: "Lịch hẹn trả xe", path: "/advisor/pickup-appointments", icon: "calendar", group: "Thanh toán & bàn giao" },
    { label: "Thanh toán", path: "/advisor/payments", icon: "dollar", group: "Thanh toán & bàn giao" },
    { label: "Khách hàng", path: "/advisor/customers", icon: "users", group: "Khách hàng" },
    { label: "Xe của khách hàng", path: "/advisor/customer-cars", icon: "car", group: "Khách hàng" },
    { label: "Phản hồi khách hàng", path: "/advisor/reviews", icon: "star", group: "Khách hàng" },
  ],
  admin: [
    { label: "Tổng quan", path: "/admin", icon: "dashboard", group: "Điều hành" },
    { label: "Lịch hẹn", path: "/admin/appointments", icon: "calendar", group: "Điều hành" },
    { label: "Phiếu sửa chữa", path: "/admin/repair-orders", icon: "clipboard", group: "Điều hành" },
    { label: "Lịch sử nhân công", path: "/admin/workforce-history", icon: "history", group: "Điều hành" },
    { label: "Lịch sử bảo dưỡng", path: "/admin/maintenance-history", icon: "history", group: "Điều hành" },
    { label: "Hoá đơn & thanh toán", path: "/admin/invoices", icon: "dollar", group: "Điều hành" },
    { label: "Duyệt ngoại lệ biên bản", path: "/admin/handover-exceptions", icon: "shield", group: "Điều hành" },
    { label: "Báo cáo", path: "/admin/reports", icon: "chart", group: "Điều hành" },
    { label: "Khách hàng", path: "/admin/customers", icon: "users", group: "Con người" },
    { label: "Nhân sự", path: "/admin/staff", icon: "id-card", group: "Con người" },
    { label: "Tài khoản", path: "/admin/accounts", icon: "shield", group: "Con người" },
    { label: "Đánh giá", path: "/admin/reviews", icon: "star", group: "Con người" },
    { label: "Tin nhắn liên hệ", path: "/admin/contact-messages", icon: "clipboard", group: "Con người" },
    { label: "Dịch vụ", path: "/admin/services", icon: "wrench", group: "Danh mục" },
    { label: "Gói bảo dưỡng", path: "/admin/maintenance-packages", icon: "layers", group: "Danh mục" },
    { label: "Khuyến mãi", path: "/admin/promotions", icon: "tag", group: "Danh mục" },
    { label: "Phụ tùng & kho", path: "/admin/inventory", icon: "box", group: "Danh mục" },
    // Trang thật (API /api/admin/vehicle-brands…), thay cho bản demo dữ liệu giả.
    { label: "Hãng & dòng xe", path: "/admin/vehicle-brands", icon: "car", group: "Danh mục" },
    { label: "Lịch làm việc", path: "/admin/working-hours", icon: "clock", group: "Hệ thống" },
    { label: "Thông tin gara", path: "/admin/garage", icon: "store", group: "Hệ thống" },
    { label: "Nhật ký hệ thống", path: "/admin/audit-logs", icon: "history", group: "Hệ thống" },
  ],
};

/** Tên khu vực làm việc — mục đầu tiên của breadcrumb. */
export const areaInfo: Record<ShellArea, { name: string; home: string }> = {
  customer: { name: "Khách hàng", home: "/customer/appointments" },
  advisor: { name: "Cố vấn dịch vụ", home: "/advisor" },
  admin: { name: "Quản trị", home: "/admin" },
};

/** Trang chi tiết không có trong menu: khai báo cha để breadcrumb đúng. */
const detailPages: Array<{ area: ShellArea; pattern: RegExp; parent: string; label: string }> = [
  { area: "advisor", pattern: /^\/advisor\/service-orders\/[^/]+$/, parent: "/advisor/service-orders", label: "Chi tiết phiếu" },
];

/** Trang riêng không nằm trong menu (mở từ menu tài khoản): breadcrumb Khu vực › Trang. */
const standalonePages: Array<{ area: ShellArea; path: string; label: string }> = [
  { area: "admin", path: "/admin/profile", label: "Hồ sơ của bạn" },
  { area: "advisor", path: "/advisor/profile", label: "Hồ sơ của bạn" },
];

export type Crumb = { label: string; to?: string };

/** So khớp menu theo bộ lọc nghiệp vụ, không dựa vào thứ tự hoặc tham số URL phụ. */
export function isNavigationCurrent(area: ShellArea, path: string, pathname: string, search: string) {
  const [targetPath, targetQuery] = path.split('?');
  const currentStatus = new URLSearchParams(search).get('status');
  if (targetQuery) {
    return pathname === targetPath && currentStatus === new URLSearchParams(targetQuery).get('status');
  }
  if (path === areaInfo[area].home) return pathname === path;
  // Danh sách phiếu cần nhường trạng thái sáng cho các menu có bộ lọc riêng.
  if (area === 'advisor' && path === '/advisor/service-orders' && pathname === path) {
    const filteredStatuses = shellNavigation.advisor.filter(x => x.path.startsWith(`${path}?`))
      .map(x => new URLSearchParams(x.path.split('?')[1]).get('status'));
    return !currentStatus || !filteredStatuses.includes(currentStatus);
  }
  return pathname === path || pathname.startsWith(`${path}/`);
}

/** Breadcrumb theo URL hiện tại: Khu vực › (Nhóm) › Trang [› Chi tiết]. */
export function crumbs(area: ShellArea, pathname: string, search: string): Crumb[] {
  const items = shellNavigation[area];
  const root: Crumb = { label: areaInfo[area].name, to: areaInfo[area].home };
  const detail = detailPages.find(d => d.area === area && d.pattern.test(pathname));
  const current = items.find(i => i.path.includes('?') && isNavigationCurrent(area,i.path,pathname,search))
    ?? items.find(i => i.path === (detail?.parent ?? pathname))
    ?? items.find(i => isNavigationCurrent(area,i.path,pathname,search));
  const standalone = standalonePages.find(p => p.area === area && p.path === pathname);
  if (!current && standalone) return [root, { label: standalone.label }];
  if (!current) return [root];
  if (current.path === areaInfo[area].home) return [{ label: current.label }];
  if (detail) return [root, { label: current.label, to: current.path }, { label: detail.label }];
  return [root, { label: current.label }];
}

/** Gom mục menu theo nhóm, giữ nguyên thứ tự khai báo. */
export function navGroups(area: ShellArea): Array<{ label: string; items: ShellNavItem[] }> {
  const groups: Array<{ label: string; items: ShellNavItem[] }> = [];
  for (const item of shellNavigation[area]) {
    const label = item.group ?? "";
    const last = groups[groups.length - 1];
    if (last && last.label === label) last.items.push(item);
    else groups.push({ label, items: [item] });
  }
  return groups;
}
