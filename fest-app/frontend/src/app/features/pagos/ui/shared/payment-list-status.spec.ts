import { TestBed } from '@angular/core/testing';
import { PaymentStatus } from '../../domain/payment.models';
import { PaymentListStatus } from './payment-list-status';

describe('PaymentListStatus', () => {
  for (const [refundedAmountCents, label, returned, remaining] of [
    [500, 'Devolución parcial', '5,00 €', '13,95 €'],
    [1895, 'Devolución total', '18,95 €', '0,00 €'],
  ] as const) {
    it(label, () => {
      const fixture = TestBed.createComponent(PaymentListStatus);
      fixture.componentRef.setInput('payment', { status: PaymentStatus.Refunded, amountCents: 1895, refundedAmountCents });
      fixture.detectChanges();
      const el: HTMLElement = fixture.nativeElement;
      expect(el.querySelector('.status-badge')?.textContent?.trim()).toBe(label);
      expect(Array.from(el.querySelectorAll('dd'), d => d.textContent?.replace(/\s/g, ' '))).toEqual([returned, remaining]);
    });
  }

  it('keeps the original status when no money has been returned', () => {
    const fixture = TestBed.createComponent(PaymentListStatus);
    fixture.componentRef.setInput('payment', { status: PaymentStatus.Paid, amountCents: 1895, refundedAmountCents: null });
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('app-payment-status-badge')).not.toBeNull();
    expect(fixture.nativeElement.querySelector('dl')).toBeNull();
  });
});
