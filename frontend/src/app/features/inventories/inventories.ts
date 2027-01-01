import { Component, inject, signal, computed } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { WorkspaceService } from '../../core/auth/workspace.service';
import {
  InventoryRoot,
  InventoryIndex,
  InventoryItem,
  InventoryLocation,
  InventoryDashboard,
  InventoryAccess,
  InventoryGrant,
  InventoryUpdate,
  InventoryRegister,
} from '../../api/models';
import {
  listInventories,
  initializeInventory,
  getInventoryDashboard,
  listInventoryItems,
  getInventoryItem,
  registerInventoryItem,
  updateInventoryItem,
  retireInventoryItem,
  listInventoryLocations,
  createInventoryLocation,
  updateInventoryLocation,
  listInventoryAccess,
  assignInventoryAccess,
} from '../../api/functions';
import { Observable } from 'rxjs';

const types = {
  EQUIPO: {
    block: 'equipment',
    label: 'Equipo',
    fields: {
      assetTag: 'Etiqueta de activo',
      condition: 'Condición',
      maintenanceOn: 'Próximo mantenimiento',
    },
  },
  MATERIAL: {
    block: 'material',
    label: 'Material',
    fields: { minimum: 'Existencia mínima', reorder: 'Punto de reorden' },
  },
  REACTIVO: {
    block: 'reagent',
    label: 'Reactivo',
    fields: {
      cas: 'Número CAS',
      concentration: 'Concentración',
      hazard: 'Clase de peligro',
      lot: 'Lote',
      minimum: 'Existencia mínima',
    },
  },
  SOFTWARE: {
    block: 'software',
    label: 'Software',
    fields: {
      licenseType: 'Tipo de licencia',
      seats: 'Número de licencias',
      supplier: 'Proveedor',
    },
  },
  INFRAESTRUCTURA: {
    block: 'infrastructure',
    label: 'Infraestructura',
    fields: { systemType: 'Tipo de sistema', specification: 'Especificación técnica' },
  },
} as const;
type Kind = keyof typeof types;
type Header = { 'X-XSRF-TOKEN': string; 'Idempotency-Key': string; 'If-Match': string };
@Component({
  selector: 'app-inventories',
  imports: [FormsModule, RouterLink],
  providers: [WorkspaceService],
  templateUrl: './inventories.html',
  styles: [
    `
      :host {
        display: block;
        max-width: 76rem;
        margin: auto;
      }
      header,
      nav,
      .line,
      .stats {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 0.8rem;
      }
      header {
        justify-content: space-between;
      }
      h2,
      h3 {
        margin-block: 0.8rem;
      }
      .stats {
        margin: 1.25rem 0;
        padding: 1rem;
        background: #e2eef2;
        border-left: 4px solid #1b6179;
        gap: 1.6rem;
      }
      .stats b {
        font-size: 1.4rem;
        margin-right: 0.35rem;
      }
      nav {
        border-bottom: 1px solid #b9cdd7;
        padding-bottom: 1rem;
      }
      nav button[aria-pressed='false'],
      .secondary {
        background: white;
        color: #154961;
        border: 1px solid #9ebcc7;
      }
      fieldset {
        border: 0;
        min-width: 0;
        margin: 0;
        padding: 0;
      }
      .columns {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 1.75rem;
      }
      .fields {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(min(12rem, 100%), 1fr));
        gap: 0.8rem;
        margin-block: 1rem;
      }
      label {
        display: grid;
        gap: 0.35rem;
        min-width: 0;
      }
      input,
      select,
      textarea {
        box-sizing: border-box;
        width: 100%;
        max-width: 100%;
        min-width: 0;
      }
      .row {
        display: flex;
        align-items: center;
        gap: 0.75rem;
        justify-content: space-between;
        border-bottom: 1px solid #cedde4;
        padding: 0.75rem 0;
        overflow-wrap: anywhere;
      }
      .row button {
        flex-shrink: 0;
      }
      small {
        display: block;
        margin-top: 0.3rem;
      }
      .danger {
        background: #982e37;
      }
      [role='alert'] {
        color: #982e37;
      }
      [role='status'] {
        color: #125a44;
      }
      button:disabled {
        opacity: 0.58;
      }
      @media (max-width: 760px) {
        .columns {
          grid-template-columns: 1fr;
        }
        .row {
          flex-wrap: wrap;
        }
      }
    `,
  ],
})
export class Inventories {
  protected work = inject(WorkspaceService);
  protected index = signal<InventoryIndex | null>(null);
  protected root = signal<InventoryRoot | null>(null);
  protected stats = signal<InventoryDashboard | null>(null);
  protected items = signal<InventoryItem[]>([]);
  protected locations = signal<InventoryLocation[]>([]);
  protected people = signal<InventoryAccess[]>([]);
  protected next = signal<string | null>(null);
  protected notice = signal('');
  protected section = 'Artículos';
  protected search = '';
  protected person = '';
  protected types = types;
  protected kinds = Object.keys(types) as Kind[];
  protected kind: Kind = 'EQUIPO';
  protected detail: Record<string, string | number | null> = {};
  protected selection: InventoryItem | null = null;
  protected fields = this.blank();
  protected reason = '';
  protected location = { id: '', name: '', kind: '', parentId: null as string | null, version: 0 };
  protected admin = computed(() => this.root()?.level === 'ADMIN' && this.root()?.active);
  protected editable = computed(() => this.root()?.level !== 'LECTOR' && this.root()?.active);
  protected tree = computed(() => {
    const rows = this.locations();
    const result: { location: InventoryLocation; path: string }[] = [];
    const visit = (parent: string | null, path: string) => {
      for (const location of rows.filter((x) => x.parentId === parent)) {
        const full = path + location.name;
        result.push({ location, path: full });
        visit(location.id, full + ' / ');
      }
    };
    visit(null, '');
    return result;
  });
  private retry?: { input: string; key: string };

  constructor() {
    this.load();
  }
  protected load(id?: string) {
    this.work.run(this.work.api.invoke(listInventories), (r) => {
      this.index.set(r.data);
      this.choose(r.data.items.find((x) => x.id === id) ?? r.data.items[0] ?? null);
    });
  }
  protected choose(root: InventoryRoot | null) {
    this.root.set(root);
    this.section = 'Artículos';
    this.stats.set(null);
    this.items.set([]);
    this.people.set([]);
    this.locations.set([]);
    this.next.set(null);
    this.search = '';
    this.person = '';
    this.resetItem();
    this.resetLocation();
    if (!root) return;
    const inventory = root.id;
    this.work.run(this.work.api.invoke(getInventoryDashboard, { inventory }), (r) =>
      this.stats.set(r.data),
    );
    this.work.run(this.work.api.invoke(listInventoryLocations, { inventory }), (r) =>
      this.locations.set(r.data.items),
    );
    this.find();
  }
  protected find(more = false) {
    const inventory = this.root()!.id;
    this.work.run(
      this.work.api.invoke(listInventoryItems, {
        inventory,
        q: this.search.trim() || undefined,
        after: more ? (this.next() ?? undefined) : undefined,
      }),
      (r) => {
        this.items.set(more ? [...this.items(), ...r.data.items] : r.data.items);
        this.next.set(r.data.nextCursor);
      },
    );
  }
  private write<T>(
    body: unknown,
    version: number,
    request: (h: Header) => Observable<{ data: T }>,
    done: (data: T) => void,
  ) {
    const input = JSON.stringify([this.root()?.id, version, body]);
    if (this.retry?.input !== input) this.retry = { input, key: crypto.randomUUID() };
    const key = this.retry.key;
    this.notice.set('');
    this.work.run(
      this.work.csrf((token) =>
        request({ 'X-XSRF-TOKEN': token, 'Idempotency-Key': key, 'If-Match': '"' + version + '"' }),
      ),
      (r) => {
        this.retry = undefined;
        done(r.data);
      },
    );
  }
  protected initialize(laboratoryId: string) {
    this.write(
      { laboratoryId },
      0,
      (h) => this.work.api.invoke(initializeInventory, { ...h, body: { laboratoryId } }),
      (r) => {
        this.load(r.id);
        this.notice.set('Inventario inicializado.');
      },
    );
  }
  protected resetLocation(row?: InventoryLocation) {
    this.location = row ? { ...row } : { id: '', name: '', kind: '', parentId: null, version: 0 };
  }
  protected saveLocation() {
    const inventory = this.root()!.id,
      { id: record, name, kind, parentId, version } = this.location,
      body = { name, kind, parentId };
    this.write(
      { record, body },
      version,
      (h) =>
        record
          ? this.work.api.invoke(updateInventoryLocation, { inventory, record, ...h, body })
          : this.work.api.invoke(createInventoryLocation, { inventory, ...h, body }),
      () => {
        this.choose(this.root());
        this.section = 'Ubicaciones';
        this.notice.set('Ubicación guardada.');
      },
    );
  }
  protected access() {
    this.section = 'Accesos';
    this.work.run(
      this.work.api.invoke(listInventoryAccess, {
        inventory: this.root()!.id,
        q: this.person.trim() || undefined,
      }),
      (r) => this.people.set(r.data.items),
    );
  }
  protected grant(row: InventoryAccess, value: string) {
    const level = value as InventoryGrant['level'];
    this.write(
      { id: row.id, level },
      row.version,
      (h) =>
        this.work.api.invoke(assignInventoryAccess, {
          ...h,
          inventory: this.root()!.id,
          record: row.id,
          body: { level },
        }),
      () => {
        this.access();
        this.notice.set('Acceso actualizado.');
      },
    );
  }
  private blank() {
    return {
      name: '',
      code: '',
      locationId: '',
      quantity: '1',
      unit: 'PIEZA',
      serial: '',
      brand: '',
      model: '',
      description: '',
      acquiredOn: '',
      expiresOn: '',
    };
  }
  protected resetItem() {
    this.selection = null;
    this.kind = 'EQUIPO';
    this.fields = this.blank();
    this.detail = {};
    this.reason = '';
  }
  protected attributes() {
    return Object.entries(types[this.kind].fields);
  }
  protected open(record: string) {
    this.work.run(
      this.work.api.invoke(getInventoryItem, { inventory: this.root()!.id, record }),
      (r) => {
        const item = r.data;
        this.selection = item;
        this.kind = item.type;
        this.reason = '';
        for (const key of Object.keys(this.fields) as (keyof typeof this.fields)[])
          this.fields[key] = item[key] ?? '';
        this.detail = { ...item[types[this.kind].block] };
      },
    );
  }
  protected save() {
    const inventory = this.root()!.id;
    const { quantity, unit, locationId, ...common } = this.fields;
    const detail = Object.fromEntries(
      this.attributes().map(([key]) => [
        key,
        this.detail[key] === '' ? null : (this.detail[key] ?? null),
      ]),
    );
    const body = {
      ...common,
      type: this.kind,
      [types[this.kind].block]: detail,
    } as InventoryUpdate;
    const row = this.selection;
    this.write(
      { record: row?.id, body, quantity, unit, locationId },
      row?.version ?? 0,
      (h) =>
        row
          ? this.work.api.invoke(updateInventoryItem, { ...h, inventory, record: row.id, body })
          : this.work.api.invoke(registerInventoryItem, {
              ...h,
              inventory,
              body: { ...body, quantity, unit, locationId } as InventoryRegister,
            }),
      () => {
        this.choose(this.root());
        this.notice.set(row ? 'Artículo actualizado.' : 'Artículo registrado.');
      },
    );
  }
  protected retire() {
    const row = this.selection!;
    this.write(
      { id: row.id, reason: this.reason },
      row.version,
      (h) =>
        this.work.api.invoke(retireInventoryItem, {
          ...h,
          inventory: this.root()!.id,
          record: row.id,
          body: { reason: this.reason },
        }),
      () => {
        this.choose(this.root());
        this.notice.set('Artículo retirado. Su historial se conserva.');
      },
    );
  }
}
