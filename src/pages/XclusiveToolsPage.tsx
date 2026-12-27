import React, { useEffect, useMemo, useState } from 'react';

type XclusiveItem = {
  id: number; type: 'tool' | 'picture' | 'gift_package'; name: string; description: string;
  image: string; price: number; currency: string; number_of_pictures: number;
  number_of_videos: number; available: boolean;
};
type Catalogue = { tools: XclusiveItem[]; pictures: XclusiveItem[]; gift_packages: XclusiveItem[]; total: number; pages_fetched: number };

export const XclusiveToolsPage: React.FC<{ initialTab?: 'tool' | 'picture' | 'gift_package' }> = ({ initialTab = 'tool' }) => {
  const [catalogue, setCatalogue] = useState<Catalogue | null>(null);
  const [tab, setTab] = useState<'tool' | 'picture' | 'gift_package'>(initialTab);
  const [search, setSearch] = useState('');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  useEffect(() => {
    let active = true;
    fetch('/api/xclusive-tools.php', { headers: { Accept: 'application/json' } })
      .then(async response => {
        const result = await response.json();
        if (!response.ok || !result.success) throw new Error(result.error || 'Could not load products.');
        return result.data as Catalogue;
      })
      .then(data => { if (active) setCatalogue(data); })
      .catch(err => { if (active) setError(err instanceof Error ? err.message : 'Could not load products.'); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, []);

  const items = useMemo(() => {
    const source = tab === 'tool' ? catalogue?.tools : tab === 'picture' ? catalogue?.pictures : catalogue?.gift_packages;
    return (source || []).filter(item => item.available && (item.name.toLowerCase().includes(search.toLowerCase()) || item.description.toLowerCase().includes(search.toLowerCase())));
  }, [catalogue, tab, search]);

  const formatPrice = (price: number) => '₦' + price.toLocaleString('en-NG', { maximumFractionDigits: 2 });
  return (
    <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 pb-24 space-y-6">
      <div className="border-b border-slate-200 pb-5">
        <p className="text-xs font-bold uppercase tracking-wider text-blue-600">Surest Plug Marketplace</p>
        <h1 className="text-2xl sm:text-3xl font-extrabold text-slate-900 mt-1">{tab === 'picture' ? 'Working Pictures' : tab === 'gift_package' ? 'Gift Packages' : 'Working Tools'}</h1>
        <p className="text-sm text-slate-500 mt-2">Browse available tools, tutorials and picture collections.</p>
      </div>
      <div className="flex flex-col sm:flex-row gap-3 sm:items-center sm:justify-between">
        <div className="inline-flex p-1 bg-slate-100 rounded-xl gap-1">
          <button onClick={() => setTab('tool')} className={`px-4 py-2 rounded-lg text-sm font-semibold ${tab === 'tool' ? 'bg-white text-blue-700 shadow-sm' : 'text-slate-600'}`}>Working Tools ({catalogue?.tools.length ?? 0})</button>
          <button onClick={() => setTab('picture')} className={`px-4 py-2 rounded-lg text-sm font-semibold ${tab === 'picture' ? 'bg-white text-blue-700 shadow-sm' : 'text-slate-600'}`}>Working Pictures ({catalogue?.pictures.length ?? 0})</button>
          <button onClick={() => setTab('gift_package')} className={`px-4 py-2 rounded-lg text-sm font-semibold ${tab === 'gift_package' ? 'bg-white text-blue-700 shadow-sm' : 'text-slate-600'}`}>Gift Packages ({catalogue?.gift_packages.length ?? 0})</button>
        </div>
        <input value={search} onChange={e => setSearch(e.target.value)} placeholder="Search catalogue..." className="w-full sm:max-w-xs px-4 py-2.5 text-sm rounded-xl border border-slate-200 bg-white focus:outline-none focus:ring-2 focus:ring-blue-500" />
      </div>
      {loading ? <div className="py-16 text-center text-slate-500">Loading live catalogue...</div> : error ? (
        <div className="p-5 rounded-2xl border border-rose-200 bg-rose-50 text-sm text-rose-700">{error}</div>
      ) : items.length === 0 ? (
        <div className="py-16 text-center text-slate-500">No available {tab === 'tool' ? 'tools' : tab === 'picture' ? 'picture collections' : 'gift packages'} found.</div>
      ) : (
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
          {items.map(item => (
            <article key={item.id} className="bg-white rounded-2xl border border-slate-200 overflow-hidden shadow-sm flex flex-col">
              <div className="h-48 bg-slate-100">
                {item.image ? <img src={item.image} alt={item.name} loading="lazy" className="w-full h-full object-cover" onError={e => { (e.currentTarget as HTMLImageElement).style.display = 'none'; }} /> : null}
              </div>
              <div className="p-5 flex-1 flex flex-col gap-3">
                <div className="flex items-start justify-between gap-3">
                  <h2 className="font-bold text-slate-900 leading-snug">{item.name}</h2>
                  <span className="text-sm font-extrabold text-blue-700 whitespace-nowrap">{formatPrice(item.price)}</span>
                </div>
                {item.description && <p className="text-xs text-slate-500">{item.description}</p>}
                <div className="text-xs text-slate-500 flex gap-3 mt-auto">
                  <span>{item.number_of_pictures.toLocaleString()} pictures</span>
                  <span>{item.number_of_videos.toLocaleString()} videos</span>
                </div>
                <button type="button" disabled className="w-full py-2.5 rounded-xl bg-slate-100 text-slate-500 text-xs font-bold cursor-not-allowed">Checkout coming soon</button>
              </div>
            </article>
          ))}
        </div>
      )}
      <p className="text-[11px] text-slate-400 text-center">Live supplier catalogue. Orders are not enabled until delivery confirmation is completed.</p>
    </div>
  );
};
