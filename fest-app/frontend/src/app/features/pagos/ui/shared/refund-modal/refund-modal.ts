// ═══════════════════════════════════════════════════════════════════
// src/app/features/pagos/ui/shared/refund-modal/refund-modal.ts
//
// Modal de confirmación y formulario de reembolso.
// Reutiliza el patrón de ConfirmModal existente en el proyecto.
// ═══════════════════════════════════════════════════════════════════

import {
  ChangeDetectionStrategy, Component, DestroyRef,
  inject, input, output, signal,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { finalize } from 'rxjs';
import { PaymentDetail, RefundRequest } from '../../../domain/payment.models';
import { ToastService } from '../../../../shared/components/toast/toast.service';
import { RefundService } from '../../../data/refund.service';

@Component({
  selector: 'app-refund-modal',
  standalone: true,
  imports: [FormsModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './refund-modal.html',
  styleUrls: ['./refund-modal.scss'],
})
export class RefundModal {
  private readonly refundService = inject(RefundService);
  private readonly toastService  = inject(ToastService);
  private readonly destroyRef    = inject(DestroyRef);

  readonly payment = input.required<PaymentDetail>();

  /** Emite el PaymentDetail actualizado tras el reembolso exitoso */
  readonly refunded = output<PaymentDetail>();
  readonly cancelled = output<void>();

  // Estado del formulario
  refundType           = 'full';
  partialAmountEuros   = '';
  reason               = '';

  readonly refunding      = signal(false);
  readonly errorMessage   = signal<string | null>(null);
  readonly partialAmountError = signal<string | null>(null);
  readonly reasonError    = signal<string | null>(null);

  onConfirm(): void {
    if (this.refunding() || !this.payment().isRefundable || this.payment().refundableAmountCents <= 0) return;
    if (!this.validate()) return;

    const amountCents = this.refundType === 'full'
      ? this.payment().refundableAmountCents
      : Math.round(parseFloat(this.partialAmountEuros) * 100);

    const request: RefundRequest = {
      amountCents,
      expectedRefundedCents: this.payment().refundedAmountCents ?? 0,
      reason: this.reason.trim(),
    };

    this.refunding.set(true);
    this.errorMessage.set(null);

    this.refundService.refund(this.payment().id, request)
      .pipe(
        finalize(() => this.refunding.set(false)),
        takeUntilDestroyed(this.destroyRef),
      )
      .subscribe({
        next: updated => {
          this.toastService.showSuccess('↩️ Reembolso procesado correctamente.');
          this.refunded.emit(updated);
        },
        error: err => {
          const msg = err.status === 409 ? 'El pago ha cambiado. Recarga el detalle antes de continuar.' : 'No se pudo confirmar el reembolso. Comprueba el estado antes de reintentar.';
          this.errorMessage.set(`⚠️ ${msg}`);
        },
      });
  }

  onCancel(): void {
    if (this.refunding()) return;
    this.cancelled.emit();
  }

  private validate(): boolean {
    let valid = true;

    this.partialAmountError.set(null);
    this.reasonError.set(null);

    if (this.refundType === 'partial') {
      const euros = parseFloat(this.partialAmountEuros);
      const maxEuros = this.payment().refundableAmountCents / 100;

      if (!/^\d+(?:\.\d{1,2})?$/.test(String(this.partialAmountEuros)) || !Number.isFinite(euros) || euros <= 0) {
        this.partialAmountError.set('Introduce un importe positivo con dos decimales como máximo.');
        valid = false;
      } else if (euros > maxEuros) {
        this.partialAmountError.set(
          `El importe no puede superar ${this.formatAmount(this.payment().refundableAmountCents)}.`
        );
        valid = false;
      }
    }

    if (!this.reason.trim()) {
      this.reasonError.set('El motivo del reembolso es obligatorio.');
      valid = false;
    }

    return valid;
  }

  formatAmount(cents: number): string {
    return (cents / 100).toLocaleString('es-ES', { style: 'currency', currency: 'EUR' });
  }
}
