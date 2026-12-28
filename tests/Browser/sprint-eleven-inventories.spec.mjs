import { test, expect } from '@playwright/test';

const id = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
const location = '01ARZ3NDEKTSV4RRFFQ69G5FAW';
const child = '01ARZ3NDEKTSV4RRFFQ69G5FAX';

async function workspace(page, level) {
    const writes = [];
    await page.route('**/api/v1/me', (route) =>
        route.fulfill({
            json: {
                data: {
                    id,
                    status: 'ACTIVA',
                    displayName: 'Cuenta de ensayo',
                    email: null,
                    roles: [],
                    permissions: [],
                    scopes: [],
                    sessionExpiresAt: new Date(Date.now() + 300000).toISOString(),
                },
            },
        }),
    );
    await page.route('**/sanctum/csrf-cookie', (route) =>
        route.fulfill({
            status: 204,
            headers: { 'Set-Cookie': 'XSRF-TOKEN=fixture-sprint11; Path=/; SameSite=Lax' },
        }),
    );
    await page.route(/\/api\/v1\/inventories(?:[/?]|$)/, (route) => {
        const request = route.request();
        const path = new URL(request.url()).pathname;
        const reply = (data) => route.fulfill({ json: { data } });
        if (request.method() !== 'GET') {
            writes.push({ body: request.postDataJSON(), headers: request.headers() });
            return reply({ id: child, version: 1 });
        }
        if (path.endsWith('/inventories'))
            return reply({
                items: [
                    {
                        id,
                        level,
                        laboratoryId: id,
                        active: true,
                        code: 'LAB',
                        name: 'Laboratorio piloto',
                    },
                ],
                available: [],
            });
        if (path.endsWith('/locations'))
            return reply({
                items: [
                    { id: child, name: 'Estante', kind: 'Mueble', version: 1, parentId: location },
                    { id: location, name: 'Sala', kind: 'Sala', version: 1, parentId: null },
                ],
            });
        if (path.endsWith('/dashboard'))
            return reply({ locations: 2, total: 0, retired: 0, byType: {} });
        if (path.endsWith('/items')) return reply({ items: [], nextCursor: null });
        throw new Error('Ruta no esperada ' + path);
    });
    await page.goto('/portal/inventories');
    await expect(page.getByText('No se encontraron artículos.')).toBeVisible();
    return writes;
}

test('lector consulta el árbol sin formularios ni accesos', async ({ page }) => {
    await workspace(page, 'LECTOR');
    await expect(page.getByRole('button', { name: 'Registrar artículo' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Accesos' })).toHaveCount(0);
    await page.getByRole('button', { name: 'Ubicaciones' }).click();
    await expect(page.getByText('Sala / Estante')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Editar' })).toHaveCount(0);
});

test('editor envía sólo el detalle elegido y conserva la ubicación anidada', async ({ page }) => {
    const writes = await workspace(page, 'EDITOR');
    await page.getByLabel('Etiqueta de activo').fill('NO-ENVIAR');
    await page.getByRole('combobox', { name: 'Tipo', exact: true }).selectOption('SOFTWARE');
    await page.getByLabel('Código', { exact: true }).fill('S11-SW');
    await page.getByLabel('Nombre', { exact: true }).fill('Licencia de ensayo');
    await page.getByRole('combobox', { name: 'Ubicación', exact: true }).selectOption(child);
    await page.getByLabel('Número de licencias').fill('4');
    await page.getByRole('button', { name: 'Registrar artículo' }).click();
    await expect(page.getByText('Artículo registrado.')).toBeVisible();
    expect(writes).toHaveLength(1);
    expect(writes[0].body).toMatchObject({
        type: 'SOFTWARE',
        locationId: child,
        software: { seats: 4 },
    });
    expect(writes[0].body).not.toHaveProperty('equipment');
    expect(writes[0].headers['idempotency-key']).toBeTruthy();
    expect(writes[0].headers['x-xsrf-token']).toBeTruthy();
});
