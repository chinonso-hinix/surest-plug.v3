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
  description: string;
  supplier_price: number;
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
  if (value?.data && typeof value.data === 'object') return records<T>(value.data);
  return [];
}

export async function getLogsPollCategories(isAdmin = false) {
  const result = await request<any>('/categories');
  if (!result.success) return { success: false, error: result.error };
  const data = records<any>(result.data)
    .filter(c => !/smm|boost|follower|likes|views|subscriber/i.test(String(c.name || c.slug || '')))
    .map(c => ({
      id: String(c.id ?? c.slug ?? ''),
      name: String(c.name || c.short_name || c.slug || 'Accounts'),
      slug: String(c.slug || c.id || ''),
      product_count: Number(c.product_count || 0)
    }));
  return { success: true, data };
}

export async function getLogsPollProducts(category?: string, isAdmin = false) {
  const allProducts: any[] = [];
  // LogsPoll's documented catalogue can exceed 20 pages (the supplied example reports 63).
  // Keep a hard ceiling, but never return a silently truncated catalogue.
  const maxPages = 100;
  for (let page = 1; page <= maxPages; page++) {
    const params = new URLSearchParams({ limit: '200', availability: 'in-stock', page: String(page) });
    if (category && category !== 'all') params.set('category', category);
    const result = await request<any>(`/products?${params.toString()}`);
    if (!result.success) {
      if (page === 1) return { success: false, error: result.error };
      return { success: false, error: 'LogsPoll catalogue pagination failed; an incomplete product list was not returned.' };
    }
    const pageData = (result.data as any)?.data || result.data;
    const pageProducts = records<any>(pageData);
    const reportedPages = Number(pageData?.pages);
    const reportedTotal = Number(pageData?.total);
    if (!pageProducts.length) {
      if ((Number.isFinite(reportedPages) && reportedPages > page) ||
          (Number.isFinite(reportedTotal) && reportedTotal > allProducts.length)) {
        return { success: false, error: 'LogsPoll catalogue ended before its reported total; an incomplete product list was not returned.' };
      }
      break;
    }
    allProducts.push(...pageProducts);
    // Prefer supplier metadata. Otherwise request the next page until an empty
    // page confirms completion; a short page alone is not proof of the final page.
    if (Number.isFinite(reportedPages) && reportedPages > 0 && page >= reportedPages) break;
    if (Number.isFinite(reportedTotal) && reportedTotal > 0 && allProducts.length >= reportedTotal) break;
    if (page === maxPages) {
      return { success: false, error: 'LogsPoll catalogue exceeds the supported pagination limit; an incomplete product list was not returned.' };
    }
  }
  const data = allProducts
    .filter(p => !/smm|boost|follower|likes|views|subscriber/i.test(`${p.name || p.title || ''} ${p.category_name || p.category || ''}`))
    .map(p => {
      // LogsPoll returns NGN supplier prices. Keep the existing Surest Plug selling-price
      // formula unchanged and retain the real supplier cost separately for admin accounting.
      const directPrice = Number(p.price);
      const minorPrice = Number(p.price_minor);
      const supplierPrice = Number.isFinite(directPrice) && directPrice > 0
        ? directPrice
        : Number.isFinite(minorPrice) && minorPrice > 0
          ? minorPrice / 100
          : 0;
      const sellingPrice = supplierPrice > 0 ? calculateSellingPrice(supplierPrice) : 0;
      const stock = Number(p.available_quantity ?? p.stock ?? 0);
      const rawCategory = String(p.category_name || p.category || '').trim();
      // Some legacy supplier responses put a server tier (e.g. "server1") in
      // the category field. Never display that internal routing label as a category.
      const category = /^server\d+$/i.test(rawCategory) ? 'Accounts & Logs' : (rawCategory || 'Accounts & Logs');
      return {
        id: String(p.id || p.slug || ''),
        title: String(p.name || p.title || 'Account'),
        category,
        description: String(p.description || ''),
        supplier_price: Number.isFinite(supplierPrice) ? supplierPrice : 0,
        price: sellingPrice,
        stock: Number.isFinite(stock) ? stock : 0,
        in_stock: stock > 0,
        features: []
      } satisfies LogsPollProduct;
    })
    .filter(p => p.id && p.price > 0);
  return { success: true, data };
}

export async function testLogsPollConnection() {
  const key = apiKey();
  if (!key) return { success: false, error: 'LOGSPOLL_API_KEY is not configured on the server.' };
  const [balance, categories, products] = await Promise.all([
    request<any>('/balance', true),
    request<any>('/categories'),
    request<any>('/products?limit=1')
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
