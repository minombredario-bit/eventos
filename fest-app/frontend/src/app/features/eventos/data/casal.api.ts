import { inject, Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { filter, fromEvent, merge, Subject, tap, timer } from 'rxjs';
import { environment } from '../../../../environments/environment';

export interface ReservaCasal {
  id: number;
  fecha: string;
  inicio: string;
  fin: string;
  estado: 'pendiente' | 'aprobada' | 'rechazada' | 'cancelada';
  entidad: string | null;
  propia: boolean;
  solicitante: string | null;
}

export type AccionCasal = 'aprobar' | 'rechazar' | 'cancelar';

export interface FranjaCasal {
  inicio: string;
  fin: string;
}

export interface DisponibilidadCasal {
  fecha: string;
  ahora: string;
  ocupadas: FranjaCasal[];
  pendientesPropias: FranjaCasal[];
}

@Injectable({ providedIn: 'root' })
export class CasalApi {
  private readonly http = inject(HttpClient);
  private readonly url = environment.apiUrl + '/reservas_casal';
  private readonly changes = new Subject<void>();
  readonly refresh$ = merge(
    timer(0, 30_000),
    fromEvent(window, 'focus'),
    fromEvent(document, 'visibilitychange'),
    this.changes,
  ).pipe(filter(() => !document.hidden));

  actualizar(): void {
    this.changes.next();
  }

  listar(vista: 'solicitudes' | 'calendario', desde = '', hasta = '') {
    const params: Record<string, string> = vista === 'calendario' ? { vista, desde, hasta } : { vista };
    return this.http.get<{ admin: boolean; items: ReservaCasal[] }>(this.url, { params });
  }

  disponibilidad(fecha: string) {
    return this.http.get<DisponibilidadCasal>(this.url + '/disponibilidad', { params: { fecha } });
  }

  solicitar(datos: Pick<ReservaCasal, 'fecha' | 'inicio' | 'fin'>) {
    return this.http.post<void>(this.url, datos).pipe(tap(() => this.changes.next()));
  }

  resolver(id: number, accion: AccionCasal) {
    return this.http.post<void>(this.url + '/' + id + '/' + accion, {}).pipe(tap(() => this.changes.next()));
  }
}
