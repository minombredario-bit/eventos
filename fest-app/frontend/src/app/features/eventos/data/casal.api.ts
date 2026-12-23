import { inject, Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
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

@Injectable({ providedIn: 'root' })
export class CasalApi {
  private readonly http = inject(HttpClient);
  private readonly url = environment.apiUrl + '/reservas_casal';

  listar() {
    return this.http.get<{ admin: boolean; items: ReservaCasal[] }>(this.url);
  }

  solicitar(datos: Pick<ReservaCasal, 'fecha' | 'inicio' | 'fin'>) {
    return this.http.post<void>(this.url, datos);
  }

  resolver(id: number, accion: AccionCasal) {
    return this.http.post<void>(this.url + '/' + id + '/' + accion, {});
  }
}
