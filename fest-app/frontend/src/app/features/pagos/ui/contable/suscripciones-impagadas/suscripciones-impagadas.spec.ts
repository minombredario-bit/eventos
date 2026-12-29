import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { AuthStore } from '../../../../../core/auth/auth-store';
import { AdminPaymentService } from '../../../data/admin-payment.service';
import { Subscription, SubscriptionStatus } from '../../../domain/payment.models';
import { SuscripcionesImpagadas } from './suscripciones-impagadas';

describe('SuscripcionesImpagadas: cancelación', () => {
  const subscription: Subscription = {
    id: 'subscription-1', userName: 'Socio', status: SubscriptionStatus.Unpaid,
    monthlyAmountCents: 1500, nextBillingDate: null, expiresAt: null,
    failedAttempts: 3, maxFailedAttempts: 3, retryCount: 0, nextRetryDate: null,
    definitivelyFailed: false, createdAt: '2026-01-01T00:00:00Z',
    activatedAt: null, cancelledAt: null, cardMaskDisplay: null, cardExpiry: null,
    hasValidToken: false,
  };
  const user = signal({ roles: ['ROLE_CONTABLE'] });
  let cancelSubscription: jasmine.Spy;

  beforeEach(() => {
    user.set({ roles: ['ROLE_CONTABLE'] });
    cancelSubscription = jasmine.createSpy().and.returnValue(of({ message: 'Cancelada' }));
    TestBed.configureTestingModule({
      imports: [SuscripcionesImpagadas],
      providers: [
        provideRouter([]),
        { provide: AuthStore, useValue: { user } },
        { provide: AdminPaymentService, useValue: {
          getUnpaidSubscriptions: () => of({
            items: [subscription], totalItems: 1, totalPages: 1, page: 1,
            itemsPerPage: 10, hasNext: false, hasPrevious: false,
          }),
          cancelSubscription,
        } },
      ],
    });
  });

  it('permite al contable confirmar la cancelación', () => {
    const fixture = TestBed.createComponent(SuscripcionesImpagadas);
    fixture.detectChanges();

    const button: HTMLButtonElement | null = fixture.nativeElement.querySelector('button.cancel');
    expect(button).not.toBeNull();
    button?.click();
    expect(fixture.componentInstance.cancelTarget()).toEqual(subscription);
    fixture.componentInstance.executeCancel();
    expect(cancelSubscription).toHaveBeenCalledOnceWith(subscription.id, { reason: 'admin' });
  });

  it('no permite cancelar a un usuario ordinario', () => {
    user.set({ roles: ['ROLE_USER'] });
    const fixture = TestBed.createComponent(SuscripcionesImpagadas);
    fixture.detectChanges();

    expect(fixture.nativeElement.querySelector('button.cancel')).toBeNull();
    fixture.componentInstance.confirmCancel(subscription);
    fixture.componentInstance.executeCancel();
    expect(cancelSubscription).not.toHaveBeenCalled();
  });
});
