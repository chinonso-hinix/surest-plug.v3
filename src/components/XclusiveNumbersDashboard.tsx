import React, { useMemo } from 'react';
import { Order } from '../types';

interface XclusiveNumbersDashboardProps { orders: Order[]; }

export const XclusiveNumbersDashboard: React.FC<XclusiveNumbersDashboardProps> = ({ orders }) => {
  const supplierOrders = useMemo(() => orders.filter(order => {
    const details = (order.customer_details || {}) as Record<string, any>;
    const providerOrderId = String(details.provider_order_id || '');
    return details.provider === 'xclusive' || details.supplier === 'xclusive' || /^x[12]_/.test(providerOrderId);
  }), [orders]);

  const revenue = supplierOrders.reduce((sum, order) => sum + Number(order.amount || 0), 0);
  const active = supplierOrders.filter(order => ['pending', 'processing', 'waiting'].includes(order.status)).length;
  const completed = supplierOrders.filter(order => order.status === 'completed').length;

  return (
    <div className="space-y-6">
      <div className="bg-slate-900 rounded-3xl p-6 sm:p-8 text-white border border-slate-800 shadow-xl">
        <p className="text-xs font-bold uppercase tracking-wider text-blue-300">International Numbers · Xclusive Plugs</p>
        <h2 className="text-2xl sm:text-3xl font-extrabold mt-2">Xclusive Numbers Dashboard</h2>
        <p className="text-sm text-slate-300 mt-2">International number orders placed through Xclusive Server 1 and Server 2.</p>
      </div>
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div className="bg-white border border-slate-200 rounded-2xl p-5"><p className="text-xs text-slate-500 font-semibold">Xclusive orders</p><p className="text-2xl font-black text-slate-900 mt-1">{supplierOrders.length}</p><p className="text-xs text-slate-500 mt-1">{active} active orders</p></div>
        <div className="bg-white border border-slate-200 rounded-2xl p-5"><p className="text-xs text-slate-500 font-semibold">Completed orders</p><p className="text-2xl font-black text-emerald-600 mt-1">{completed}</p><p className="text-xs text-slate-500 mt-1">Successfully fulfilled</p></div>
        <div className="bg-white border border-slate-200 rounded-2xl p-5"><p className="text-xs text-slate-500 font-semibold">Customer revenue</p><p className="text-2xl font-black text-slate-900 mt-1">₦{revenue.toLocaleString('en-NG')}</p><p className="text-xs text-slate-500 mt-1">From Xclusive number orders recorded in Surest Plug</p></div>
      </div>
      <div className="bg-white rounded-2xl border border-slate-200 overflow-hidden">
        <div className="p-5 border-b border-slate-100"><h3 className="font-bold text-slate-900">Recent Xclusive number orders</h3><p className="text-xs text-slate-500 mt-1">Orders from both Xclusive number server pools.</p></div>
        {supplierOrders.length === 0 ? <p className="p-8 text-center text-sm text-slate-500">No Xclusive number orders recorded yet.</p> : <div className="overflow-x-auto"><table className="w-full min-w-[650px] text-left text-xs"><thead className="bg-slate-50 text-slate-500 uppercase"><tr><th className="p-3">Reference</th><th className="p-3">Customer</th><th className="p-3">Service</th><th className="p-3">Amount</th><th className="p-3">Status</th><th className="p-3">Date</th></tr></thead><tbody className="divide-y divide-slate-100">{supplierOrders.slice(0,30).map(order => <tr key={order.id}><td className="p-3 font-mono">{order.order_reference}</td><td className="p-3">{order.user_email || order.user_name}</td><td className="p-3">{order.product_name}</td><td className="p-3 font-bold">₦{Number(order.amount || 0).toLocaleString('en-NG')}</td><td className="p-3">{order.status}</td><td className="p-3">{new Date(order.created_at).toLocaleString()}</td></tr>)}</tbody></table></div>}
      </div>
    </div>
  );
};

export default XclusiveNumbersDashboard;
