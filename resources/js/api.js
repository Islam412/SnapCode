export async function api(url, options = {}) {
    const { body, headers, ...rest } = options;

    const response = await fetch(url, {
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            ...(headers || {}),
        },
        ...rest,
        body: body !== undefined && typeof body !== 'string' ? JSON.stringify(body) : body,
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
