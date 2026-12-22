/**
 * Surest Plug - LogsPoll Accounts & Logs provider.
 * Catalog endpoints are public. Supplier credentials are server-only.
 * SMM remains isolated in smmService.ts.
 */
import { calculateSellingPrice } from '../lib/pricing.ts';

const BASE_URL = (process.env.LOGSPOLL_API_BASE_URL || 'https://logspoll.com/api/v1').replace(/\/+$/, '');

export interface LogsPollCategory {
  id: string;
  name: string;
  slug: string;
  product_count: number;
}

export interface LogsPollProduct {
  id: string;
  title: string;
  category: string;
  category_id?: string;
  category_slug?: string;
  description: string;
  price: number;
  stock: number;
  in_stock: boolean;
  features: string[];
}

function apiKey(): string {
  return (process.env.LOGSPOLL_API_KEY || '').trim();
}

async function request<T>(path: string, authenticated = false): Promise<{ success: boolean; data?: T; error?: string; code?: number }> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (authenticated) {
    const key = apiKey();
    if (!key) return { success: false, error: 'LogsPoll API key is not configured on the server.', code: 503 };
    headers.Authorization = `Bearer ${key}`;
  }
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 15000);
  try {
    const response = await fetch(`${BASE_URL}${path}`, { headers, signal: controller.signal });
    const body = await response.json().catch(() => null);
    if (!response.ok) {
      return { success: false, error: response.status === 401 ? 'LogsPoll authentication failed. Check the server API key.' : (body?.message || body?.error || `LogsPoll returned HTTP ${response.status}.`), code: response.status };
    }
    return { success: true, data: body as T };
  } catch (error: any) {
    return { success: false, error: error?.name === 'AbortError' ? 'LogsPoll request timed out.' : 'Unable to connect to LogsPoll.' };
  } finally {
    clearTimeout(timeout);
  }
}

function records<T>(value: any): T[] {
  if (Array.isArray(value)) return value;
  if (Array.isArray(value?.records)) return value.records;
  if (Array.isArray(value?.products)) return value.products;
  if (Array.isArray(value?.categories)) return value.categories;
  if (value?.product && typeof value.product === 'object') return records<T>(value.product);
  if (value?.data && typeof value.data === 'object') return records<T>(value.data);
  return [];
}

function hasProductRecords(value: any): boolean {
  if (Array.isArray(value)) return true;
  if (!value || typeof value !== 'object') return false;
  if (Array.isArray(value.records) || Array.isArray(value.products)) return true;
  if (value.product && typeof value.product === 'object') return hasProductRecords(value.product);
  return value.data && typeof value.data === 'object' ? hasProductRecords(value.data) : false;
}

function hasCategoryRecords(value: any): boolean {
  if (Array.isArray(value)) return true;
  if (!value || typeof value !== 'object') return false;
  if (Array.isArray(value.records) || Array.isArray(value.categories)) return true;
  if (value.product && typeof value.product === 'object') return hasCategoryRecords(value.product);
  return value.data && typeof value.data === 'object' ? hasCategoryRecords(value.data) : false;
}
function canonicalCategorySlug(category: string): string {
  const normalized = category.toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();
  const aliases: Record<string, string[]> = {
    facebook: ['facebook', 'fb'],
    instagram: ['instagram', 'ig'],
    twitter: ['twitter', 'twitter x'],
    tiktok: ['tiktok', 'tik tok'],
    gmail: ['gmail', 'google mail'],
    vpn: ['vpn']
  };
  for (const [slug, terms] of Object.entries(aliases)) {
    if (terms.some(term => term.includes(' ') ? normalized.includes(term) : normalized.split(' ').includes(term))) return slug;
  }
  return '';
}

export async function getLogsPollCategories(isAdmin = false) {
  const result = await request<any>('/categories');
  if (!result.success) return { success: false, error: result.error };
  if (!hasCategoryRecords(result.data)) {
    return { success: false, error: 'LogsPoll returned an invalid categories response.' };
  }
  const data = records<any>(result.data)
    .filter(c => c && typeof c === 'object')
    .filter(c => !/smm|boost|follower|likes|views|subscriber/i.test(String(c.name || c.slug || '')))
    .map(c => ({
      id: String(c.id ?? c.slug ?? ''),
      name: String(c.name || c.short_name || c.slug || 'Accounts'),
      slug: String(c.slug || c.id || ''),
      product_count: Number(c.product_count || 0)
    }));
  return { success: true, data };
}

export async function getLogsPollProducts(category?: string, isAdmin = false, page = 1, search = '') {
  const safePage = Number.isInteger(page) && page > 0 ? page : 1;
  const categoryCandidates: string[] = [];
  if (category && category !== 'all') {
    const canonical = canonicalCategorySlug(category);
    if (canonical) categoryCandidates.push(canonical);
    const categoryResult = await request<any>('/categories');
    if (categoryResult.success) {
      const categoryRows = records<any>(categoryResult.data);
      const selected = categoryRows.find((row: any) => {
        const values = [row?.id, row?.slug, row?.name].filter(Boolean).map((value: any) => String(value).toLowerCase());
        return values.includes(category.toLowerCase()) || (canonical !== '' && String(row?.slug || '').toLowerCase() === canonical);
      });
      if (selected) {
        // Prefer the canonical supplier slug, then use ID/name compatibility aliases.
        for (const alias of [selected.slug, selected.id, selected.name, category]) {
          const value = String(alias || '').trim();
          if (value && !categoryCandidates.includes(value)) categoryCandidates.push(value);
        }
      }
    }
    if (!categoryCandidates.includes(category)) categoryCandidates.push(category);
  }
  if (categoryCandidates.length === 0) categoryCandidates.push('');
  let result: any = null;
  let pageData: any = null;
  for (const categoryValue of categoryCandidates) {
    // LogsPoll's public catalogue endpoint supports page/main_category/q; do not
    // send an undocumented availability filter that can make valid catalogue
    // requests fail. Stock is evaluated from each returned product below.
    const params = new URLSearchParams({ page: String(safePage) });
    if (categoryValue) params.set('main_category', categoryValue);
    if (search.trim()) params.set('q', search.trim().slice(0, 120));
    const candidate = await request<any>(`/products?${params.toString()}`);
    if (!candidate.success) {
      result = candidate;
      continue;
    }
    result = candidate;
    pageData = (candidate.data as any)?.data || candidate.data;
    if (records<any>(pageData).length > 0 || categoryValue === categoryCandidates[categoryCandidates.length - 1]) break;
  }
  if (!result?.success) return { success: false, error: result?.error || 'LogsPoll catalogue is temporarily unavailable.' };
  if (!hasProductRecords(pageData)) {
    return { success: false, error: 'LogsPoll returned an invalid catalogue page.' };
  }
  const rows = records<any>(pageData);
  const data = rows
    .filter(p => p && typeof p === 'object')
    .filter(p => !/smm|boost|follower|likes|views|subscriber/i.test(`${p.name || p.title || ''} ${p.category_name || p.category || ''}`))
    .map(p => {
      const directPrice = Number(p.price);
      const minorPrice = Number(p.price_minor);
      const supplierPrice = Number.isFinite(directPrice) && directPrice > 0
        ? directPrice
        : Number.isFinite(minorPrice) && minorPrice > 0 ? minorPrice / 100 : 0;
      const sellingPrice = supplierPrice > 0 ? calculateSellingPrice(supplierPrice) : 0;
      const stock = Number(p.available_quantity ?? p.stock ?? 0);
      const categoryObject = p.category && typeof p.category === 'object' ? p.category : {};
      const rawCategory = String(p.category_name || categoryObject.name || (typeof p.category === 'string' ? p.category : '')).trim();
      const productCategory = /^server\d+$/i.test(rawCategory) ? 'Accounts & Logs' : (rawCategory || 'Accounts & Logs');
      return {
        id: String(p.id || p.slug || ''),
        title: String(p.name || p.title || 'Account'),
        category: productCategory,
        category_id: String(p.category_id ?? categoryObject.id ?? ''),
        category_slug: String(p.category_slug ?? categoryObject.slug ?? ''),
        description: String(p.description || ''),
        price: sellingPrice,
        stock: Number.isFinite(stock) ? stock : 0,
        in_stock: stock > 0,
        features: []
      } satisfies LogsPollProduct;
    })
    .filter(p => p.id && p.price > 0);
  const paginationMeta = pageData?.pagination || (result.data as any)?.pagination || {};
  const meta = pageData?.meta || (result.data as any)?.meta || {};
  const pages = Number(pageData?.pages ?? paginationMeta.pages ?? paginationMeta.last_page ?? paginationMeta.total_pages ?? paginationMeta.totalPages ?? meta.pages ?? meta.last_page ?? meta.total_pages ?? meta.totalPages);
  const total = Number(pageData?.total ?? paginationMeta.total ?? meta.total);
  return {
    success: true,
    data,
    pagination: {
      page: safePage,
      pages: Number.isFinite(pages) && pages > 0 ? pages : null,
      total: Number.isFinite(total) && total >= 0 ? total : null
    }
  };
}

export async function testLogsPollConnection() {
  const key = apiKey();
  if (!key) return { success: false, error: 'LOGSPOLL_API_KEY is not configured on the server.' };
  const [balance, categories, products] = await Promise.all([
    request<any>('/balance', true),
    request<any>('/categories'),
    request<any>('/products?page=1')
  ]);
  if (!balance.success || !categories.success || !products.success) {
    const error = !balance.success ? balance.error : !categories.success ? categories.error : products.error;
    return { success: false, error: error || 'LogsPoll connection check failed.' };
  }
  return {
    success: true,
    data: {
      connected: true,
      provider: 'LogsPoll',
      // Do not expose the supplier wallet balance through the public Node diagnostic route.
      categories_count: records<any>(categories.data).length,
      products_count: Number((products.data as any)?.total ?? (products.data as any)?.data?.total ?? records<any>(products.data).length)
    }
  };
}

/**
 * Live ordering is intentionally fail-closed until Surest Plug has an authoritative,
 * atomic customer-wallet reservation/refund ledger and persisted idempotency records.
 */
export async function createLogsPollOrder() {
  return {
    success: false,
    code: 503,
    error: 'Accounts & Logs purchases are temporarily unavailable while secure wallet and order protection is being completed.'
  };
}
