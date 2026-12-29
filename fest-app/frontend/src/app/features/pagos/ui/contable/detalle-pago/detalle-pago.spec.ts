import { provideHttpClient } from '@angular/common/http';
import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { AuthStore } from '../../../../../core/auth/auth-store';
import { AdminPaymentService } from '../../../data/admin-payment.service';
import { PaymentDetail, PaymentMethod, PaymentStatus, PaymentType } from '../../../domain/payment.models';
import { DetallePago } from './detalle-pago';

describe('DetallePago: devoluciones', () => {
  const payment: PaymentDetail = {
    id: 'payment-1', status: PaymentStatus.Paid, statusLabel: 'Pagado',
    type: PaymentType.ActivityPayment, typeLabel: 'Actividad',
    method: PaymentMethod.RedsysRedirect, amountCents: 3000, amountFormatted: '30 €',
    currency: 'EUR', redsysOrder: 'SIMU00000001', attempts: 0,
    lastErrorMessage: null, authorizationCode: 'SIMDEV', cardMaskDisplay: null,
    cardExpiry: null, createdAt: '2026-01-01T00:00:00Z', paidAt: null, failedAt: null,
    refundedAt: null, refundedAmountCents: null, userMessage: '',
    canRetry: false, isRefundable: true, refundableAmountCents: 3000,
    refundAuthCode: null, refundRedsysOrder: null, userId: 'owner-1',
    userName: 'Socio', userEmail: 'socio@example.invalid',
    subscriptionId: null, subscriptionStatus: null, inscripcionId: null, redsysResponse: null,
  };
  const user = signal({ roles: ['ROLE_CONTABLE'] });

  beforeEach(() => {
    user.set({ roles: ['ROLE_CONTABLE'] });
    TestBed.configureTestingModule({
      imports: [DetallePago],
      providers: [
        provideHttpClient(),
        provideRouter([]),
        { provide: AuthStore, useValue: { user } },
        { provide: AdminPaymentService, useValue: { getPayment: () => of(payment) } },
        { provide: ActivatedRoute, useValue: { snapshot: { paramMap: convertToParamMap({ id: payment.id }) } } },
      ],
    });
  });

  it('permite al contable abrir la devolución de un pago reembolsable', () => {
    const fixture = TestBed.createComponent(DetallePago);
    fixture.detectChanges();

    expect(fixture.componentInstance.canRefund()).toBeTrue();
    const button: HTMLButtonElement | null = fixture.nativeElement.querySelector('.action-block--danger button');
    expect(button).not.toBeNull();
    button?.click();
    fixture.detectChanges();
    expect(fixture.componentInstance.showRefundModal()).toBeTrue();
  });

  it('oculta la devolución a un usuario ordinario o si el pago no es reembolsable', () => {
    const fixture = TestBed.createComponent(DetallePago);
    fixture.detectChanges();
    user.set({ roles: ['ROLE_USER'] });
    expect(fixture.componentInstance.canRefund()).toBeFalse();
    user.set({ roles: ['ROLE_CONTABLE'] });
    fixture.componentInstance.payment.set({ ...payment, isRefundable: false });
    expect(fixture.componentInstance.canRefund()).toBeFalse();
  });
});
