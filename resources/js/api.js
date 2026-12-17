export async function api(url, options = {}) {
    const { body, headers, ...rest } = options;
    const isFormData = typeof FormData !== 'undefined' && body instanceof FormData;

    const response = await fetch(url, {
        headers: {
            Accept: 'application/json',
            ...(isFormData ? {} : { 'Content-Type': 'application/json' }),
            ...(headers || {}),
        },
        ...rest,
        body: isFormData || typeof body === 'string' || body === undefined ? body : JSON.stringify(body),
    });

    const data = await response.json().catch(() => null);

    if (!response.ok) {
        const error = new Error(data?.message || 'حدث خطأ غير متوقع.');
        error.errors = data?.errors || {};
        error.status = response.status;
        throw error;
    }

    return data;
}
