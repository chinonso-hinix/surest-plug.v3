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
  for (let page = 1; page <= 10; page++) {
    const params = new URLSearchParams({ limit: '200', availability: 'in-stock', page: String(page) });
    if (category && category !== 'all') params.set('category', category);
    const result = await request<any>(`/products?${params.toString()}`);
    if (!result.success) {
      if (page === 1) return { success: false, error: result.error };
      break;
    }
    const pageData = (result.data as any)?.data || result.data;
    const pageProducts = records<any>(pageData);
    if (!pageProducts.length) break;
    allProducts.push(...pageProducts);
    const pages = Number(pageData?.pages ?? 1);
    if (page >= Math.max(1, pages)) break;
  }
  const data = allProducts
    .filter(p => !/smm|boost|follower|likes|views|subscriber/i.test(`${p.name || p.title || ''} ${p.category_name || ''}`))
    .map(p => {
      const price = Number(p.price ?? (Number(p.price_minor || 0) / 100));
      const stock = Number(p.available_quantity ?? 0);
      return {
        id: String(p.id || p.slug || ''),
        title: String(p.name || p.title || 'Account'),
        category: String(p.category_name || p.category || 'Accounts & Logs'),
        description: String(p.description || ''),
        // LogsPoll's catalog price is the displayed NGN price; do not apply the Surest markup twice.
        supplier_price: 0,
        price: Number.isFinite(price) ? price : 0,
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