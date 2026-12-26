import React, { useEffect, useMemo, useState } from 'react';
import { Order } from '../types';

interface LogsPanelProduct {
  id: string;
  title: string;
  category: string;
  price: number;
  supplier_price?: number;
  stock?: number;
  in_stock?: boolean;
}

interface LogsPanelDashboardProps { orders: Order[]; }

export const LogsPanelDashboard: React.FC<LogsPanelDashboardProps> = ({ orders }) => {
  const [products, setProducts] = useState<LogsPanelProduct[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  useEffect(() => {
    let active = true;
    fetch('/api/accounts-logs.php?action=products&server=2', {
      cache: 'no-store',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' }
    })
      .then(async response => {
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.error || 'Unable to load LogsPanel catalogue.');
        return Array.isArray(result.data) ? result.data as LogsPanelProduct[] : [];
      })
      .then(data => { if (active) setProducts(data); })
      .catch(err => { if (active) setError(err instanceof Error ? err.message : 'Unable to load LogsPanel catalogue.'); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, []);

  const supplierOrders = useMemo(() => orders.filter(order => {
    const details = (order.customer_details || {}) as Record<string, any>;
    return details.supplier === 'logspanel' || details.provider === 'logspanel' ||
      String(details.provider_order_id || '').startsWith('lp_');
  }), [orders]);

  const revenue = supplierOrders.reduce((sum, order) => sum + Number(order.amount || 0), 0);
  const activeOrders = supplierOrders.filter(order => ['pending', 'processing'].includes(order.status)).length;
  const inStock = products.filter(product => product.in_stock ?? Number(product.stock || 0) > 0).length;

  return (
    <div className="space-y-6">
      <div className="bg-slate-900 rounded-3xl p-6 sm:p-8 text-white border border-slate-800 shadow-xl">
        <p className="text-xs font-bold uppercase tracking-wider text-cyan-300">Accounts & Logs · Server 2</p>
        <h2 className="text-2xl sm:text-3xl font-extrabold mt-2">LogsPanel Dashboard</h2>
        <p className="text-sm text-slate-300 mt-2">Live LogsPanel catalogue and orders routed through Accounts & Logs Server 2.</p>
      </div>
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div className="bg-white border border-slate-200 rounded-2xl p-5"><p className="text-xs text-slate-500 font-semibold">Catalogue products</p><p className="text-2xl font-black text-slate-900 mt-1">{loading ? '—' : products.length}</p><p className="text-xs text-slate-500 mt-1">{loading ? 'Loading live catalogue' : error || (inStock + ' currently in stock')}</p></div>
        <div className="bg-white border border-slate-200 rounded-2xl p-5"><p className="text-xs text-slate-500 font-semibold">LogsPanel orders</p><p className="text-2xl font-black text-slate-900 mt-1">{supplierOrders.length}</p><p className="text-xs text-slate-500 mt-1">{activeOrders} pending or processing</p></div>
        <div className="bg-white border border-slate-200 rounded-2xl p-5"><p className="text-xs text-slate-500 font-semibold">Customer revenue</p><p className="text-2xl font-black text-emerald-600 mt-1">₦{revenue.toLocaleString('en-NG')}</p><p className="text-xs text-slate-500 mt-1">From LogsPanel orders recorded in Surest Plug</p></div>
      </div>
      {error && <div className="rounded-xl border border-amber-200 bg-amber-50 text-amber-800 p-4 text-sm">{error}</div>}
      <div className="bg-white rounded-2xl border border-slate-200 overflow-hidden">
        <div className="p-5 border-b border-slate-100"><h3 className="font-bold text-slate-900">Recent LogsPanel orders</h3><p className="text-xs text-slate-500 mt-1">Only orders identified as LogsPanel are shown.</p></div>
        {supplierOrders.length === 0 ? <p className="p-8 text-center text-sm text-slate-500">No LogsPanel orders recorded yet.</p> : <div className="overflow-x-auto"><table className="w-full min-w-[650px] text-left text-xs"><thead className="bg-slate-50 text-slate-500 uppercase"><tr><th className="p-3">Reference</th><th className="p-3">Customer</th><th className="p-3">Product</th><th className="p-3">Amount</th><th className="p-3">Status</th><th className="p-3">Date</th></tr></thead><tbody className="divide-y divide-slate-100">{supplierOrders.slice(0,30).map(order => <tr key={order.id}><td className="p-3 font-mono">{order.order_reference}</td><td className="p-3">{order.user_email || order.user_name}</td><td className="p-3">{order.product_name}</td><td className="p-3 font-bold">₦{Number(order.amount || 0).toLocaleString('en-NG')}</td><td className="p-3">{order.status}</td><td className="p-3">{new Date(order.created_at).toLocaleString()}</td></tr>)}</tbody></table></div>}
      </div>
    </div>
  );
};

export default LogsPanelDashboard;
