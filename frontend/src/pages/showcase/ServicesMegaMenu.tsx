import { useCallback, useEffect, useMemo, useRef, useState, type FocusEventHandler, type PointerEventHandler, type RefObject } from 'react';
import { Link } from 'react-router-dom';
import { Icon } from '../../components/ui/Icon';
import { ErrorState } from '../../components/ui/States';
import { ApiClientError } from '../../services/api';
import { userErrorMessage } from '../../services/apiError';
import { loadPublicData } from './publicData';
import { byPopularity, foldVi, type Service } from './serviceDisplay';
import { SERVICE_GUIDES } from './serviceGuides';

const ITEMS_PER_GROUP = 4;

type Props = {
  id: string;
  open: boolean;
  panelRef: RefObject<HTMLDivElement | null>;
  /** Tài khoản nhân viên không đặt lịch ở web khách nên không hiện lối tắt Đặt lịch. */
  showBooking: boolean;
  onNavigate: () => void;
  onPointerEnter: PointerEventHandler<HTMLDivElement>;
  onPointerLeave: PointerEventHandler<HTMLDivElement>;
  onBlur: FocusEventHandler<HTMLDivElement>;
};

/** Mega menu của mục Dịch vụ trên desktop: nhóm lấy từ serviceGuides, tên dịch vụ lấy thật từ API khi mở lần đầu. */
export default function ServicesMegaMenu({ id, open, panelRef, showBooking, onNavigate, onPointerEnter, onPointerLeave, onBlur }: Props) {
  const [services, setServices] = useState<Service[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [attempt, setAttempt] = useState(0);
  const controllerRef = useRef<AbortController | null>(null);
  const shouldLoad = open && services === null && error === null;

  const load = useCallback((force: boolean) => {
    controllerRef.current?.abort();
    const controller = new AbortController();
    controllerRef.current = controller;
    loadPublicData<Service[] | { data: Service[] }>('/services', controller.signal, force)
      .then(r => {
        if (controller.signal.aborted) return;
        setServices(Array.isArray(r) ? r : Array.isArray(r?.data) ? r.data : []);
        setError(null);
      })
      .catch(cause => {
        if (controller.signal.aborted || (cause instanceof ApiClientError && cause.kind === 'canceled')) return;
        setError(userErrorMessage(cause, 'Không tải được danh sách dịch vụ.'));
      });
  }, []);

  useEffect(() => {
    if (!shouldLoad && attempt === 0) return;
    if (!open || services !== null) return;
    load(attempt > 0);
    return () => controllerRef.current?.abort();
  }, [shouldLoad, attempt, open, services, load]);

  const groups = useMemo(() => SERVICE_GUIDES.map(guide => {
    const inGroup = (services ?? []).filter(s => foldVi(s.category) === foldVi(guide.category)).sort(byPopularity);
    return { guide, total: inGroup.length, top: inGroup.slice(0, ITEMS_PER_GROUP) };
  }), [services]);

  if (!open) return null;
  const loading = services === null && error === null;

  return <div id={id} ref={panelRef} className="v3ref-mega" aria-label="Nhóm dịch vụ" role="region"
    onPointerEnter={onPointerEnter} onPointerLeave={onPointerLeave} onBlur={onBlur}>
    {error && <div className="px-4 pt-3"><ErrorState compact description={error} onRetry={() => { setError(null); setAttempt(n => n + 1); }}/></div>}
    <div className={`v3ref-mega-inner${showBooking ? ' has-cta' : ''}`}>
      {groups.map(({ guide, total, top }) => {
        const href = `/services/${guide.slug}`;
        return <section key={guide.slug} className="v3ref-mega-group">
          <Link to={href} onClick={onNavigate} className="v3ref-mega-head">
            <img src={guide.image} alt="" loading="lazy" decoding="async"/>
            <span><strong>{guide.category}</strong><small>{guide.tagline}</small></span>
          </Link>
          {loading
            ? <div className="v3ref-mega-skeleton" aria-hidden="true"><i/><i/><i/></div>
            : top.length > 0 && <ul>{top.map(s => <li key={s.id}><Link to={href} onClick={onNavigate}>{s.name}</Link></li>)}</ul>}
          <Link to={href} onClick={onNavigate} className="v3ref-mega-more">
            {total > 0 ? `Xem cả ${total} dịch vụ` : 'Xem chi tiết'}<Icon name="arrow-right" size={14}/>
          </Link>
        </section>;
      })}
      {showBooking && <aside className="v3ref-mega-cta">
        <Icon name="wrench" size={22}/>
        <strong>Chưa rõ xe bị gì?</strong>
        <p>Mô tả tình trạng xe, kỹ thuật viên sẽ kiểm tra và báo giá trước khi làm.</p>
        <Link to="/booking" onClick={onNavigate}>Đặt lịch kiểm tra</Link>
      </aside>}
    </div>
    <div className="v3ref-mega-foot">
      <Link to="/services" onClick={onNavigate}>Xem tất cả dịch vụ<Icon name="arrow-right" size={14}/></Link>
    </div>
  </div>;
}
