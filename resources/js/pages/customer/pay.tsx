import { Head, Link, router } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowsClockwise,
    CaretDown,
    CaretUp,
    CheckCircle,
    Clock,
    Copy,
    Money,
    QrCode,
    Receipt,
    WarningCircle,
} from '@phosphor-icons/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import InAppPaymentPanel, {
    LAST_PAYMENT_ORDER_STORAGE_KEY,
    PAYMENT_RESULT_MESSAGE_TYPE,
    type CustomerPaymentSession,
} from '@/components/customer/InAppPaymentPanel';
import { getOrderPaymentSummary } from '@/lib/order-batches';
import { playOrderChime } from '@/lib/order-chime';
import { notifyRealtimeSync } from '@/lib/realtime-sync';
import { cn } from '@/lib/utils';

interface OrderOption {
    id: number;
    group_name: string;
    option_name: string;
    additional_price: string;
}

interface OrderItem {
    id: number;
    menu_name: string;
    quantity: number;
    batch_number?: number;
    is_followup?: boolean;
    payment_status?: 'unpaid' | 'paid';
    unit_price: string;
    total_price: string;
    customer_notes: string | null;
    status?: 'active' | 'rejected';
    options: OrderOption[];
}

interface Order {
    id: number;
    order_number: string;
    customer_name: string;
    subtotal: string;
    total_amount: string;
    order_status:
        | 'pending'
        | 'processing'
        | 'ready'
        | 'completed'
        | 'cancelled';
    payment_status: 'unpaid' | 'paid' | 'failed' | 'refunded';
    payment_method: string | null;
    payment_gateway?: string | null;
    payment_channel?: string | null;
    payment_reference?: string | null;
    settled_amount?: number;
    unpaid_balance?: number;
    notes: string | null;
    created_at: string;
    table: {
        id: number;
        table_number: string;
        name: string | null;
        qr_token: string;
    };
    items: OrderItem[];
}

interface Props {
    order: Order;
    paymentSession: CustomerPaymentSession | null;
    paymentGateway?: {
        driver?: string;
        label?: string;
        is_configured?: boolean;
        is_ready?: boolean;
    };
    paymentPolicy?: {
        allow_cash: boolean;
        allow_digital?: boolean;
        expiry_minutes: number;
    };
}

function getCsrfHeaders(): Record<string, string> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    };

    if (typeof document === 'undefined') {
        return headers;
    }

    const metaToken = document
        .querySelector('meta[name="csrf-token"]')
        ?.getAttribute('content');
    if (metaToken) {
        headers['X-CSRF-TOKEN'] = metaToken;
    }

    const xsrfMatch = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    if (xsrfMatch?.[1]) {
        try {
            headers['X-XSRF-TOKEN'] = decodeURIComponent(xsrfMatch[1]);
        } catch {
            headers['X-XSRF-TOKEN'] = xsrfMatch[1];
        }
    }

    return headers;
}

export default function CustomerPayPage({
    order,
    paymentSession,
    paymentGateway,
    paymentPolicy = {
        allow_cash: true,
        allow_digital: true,
        expiry_minutes: 15,
    },
}: Props) {
    const [activeSession, setActiveSession] =
        useState<CustomerPaymentSession | null>(paymentSession);
    const [showOrderDetails, setShowOrderDetails] = useState(false);
    const [isGeneratingQris, setIsGeneratingQris] = useState(false);
    const [isSwitchingCash, setIsSwitchingCash] = useState(false);
    const [isCheckingPayment, setIsCheckingPayment] = useState(false);
    const [localState, setLocalState] = useState<
        'paying' | 'paid' | 'expired' | 'cancelled'
    >(() => {
        if (order.payment_status === 'paid') {
            return 'paid';
        }
        if (
            order.payment_status === 'failed' ||
            paymentSession?.is_expired ||
            paymentSession?.status === 'expired' ||
            paymentSession?.status === 'failed'
        ) {
            return 'expired';
        }
        return 'paying';
    });
    const [redirectCountdown, setRedirectCountdown] = useState(3);
    const [remainingSeconds, setRemainingSeconds] = useState<number | null>(
        () => {
            if (!paymentSession?.expired_at) return null;
            const diff = Math.floor(
                (Date.parse(paymentSession.expired_at) - Date.now()) / 1000,
            );
            return diff > 0 ? diff : 0;
        },
    );

    const paidTriggeredRef = useRef(localState === 'paid');

    useEffect(() => {
        setActiveSession(paymentSession);
        if (order.payment_status === 'paid') {
            setLocalState('paid');
            paidTriggeredRef.current = true;
        } else if (
            order.payment_status === 'failed' ||
            paymentSession?.is_expired ||
            paymentSession?.status === 'expired' ||
            paymentSession?.status === 'failed'
        ) {
            setLocalState('expired');
        } else {
            setLocalState('paying');
        }
    }, [order.payment_status, paymentSession]);

    // Bersihkan keranjang lokal & simpan referensi order aktif untuk fallback Return/Cancel URL
    useEffect(() => {
        if (typeof window === 'undefined') return;
        try {
            localStorage.removeItem(`sideorder_cart_${order.table.qr_token}`);
            sessionStorage.setItem(
                LAST_PAYMENT_ORDER_STORAGE_KEY,
                order.order_number,
            );
            sessionStorage.setItem(
                `sideorder_last_order_${order.table.qr_token}`,
                order.order_number,
            );
        } catch {
            // Abaikan error penyimpanan browser
        }
    }, [order.table.qr_token, order.order_number]);

    const formatRupiah = (amount: number | string) => {
        const numeric =
            typeof amount === 'string' ? parseFloat(amount) : amount;
        const formatted = new Intl.NumberFormat('id-ID', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 0,
        }).format(Number.isFinite(numeric) ? numeric : 0);

        return `Rp ${formatted}`;
    };

    const formatCountdown = (seconds: number | null) => {
        if (seconds === null) return null;
        const mins = Math.floor(seconds / 60);
        const secs = seconds % 60;
        return `${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
    };

    const triggerPaidTransition = useCallback(() => {
        if (paidTriggeredRef.current) {
            return;
        }
        paidTriggeredRef.current = true;
        setLocalState('paid');
        setRedirectCountdown(3);
        notifyRealtimeSync('customer-order');

        try {
            if (
                localStorage.getItem('sideline_customer_sound') !== 'disabled'
            ) {
                playOrderChime();
            }
        } catch {
            // Abaikan error audio
        }

        toast.success(
            `Pembayaran QRIS untuk Pesanan #${order.order_number} LUNAS!`,
            { duration: 5000 },
        );
    }, [order.order_number]);

    // Countdown real-time masa berlaku QRIS
    useEffect(() => {
        if (!activeSession?.expired_at || localState !== 'paying') {
            return;
        }

        const updateRemaining = () => {
            const diff = Math.floor(
                (Date.parse(String(activeSession.expired_at)) - Date.now()) /
                    1000,
            );
            if (diff <= 0) {
                setRemainingSeconds(0);
            } else {
                setRemainingSeconds(diff);
            }
        };

        updateRemaining();
        const timer = setInterval(updateRemaining, 1000);
        return () => clearInterval(timer);
    }, [activeSession?.expired_at, localState]);

    // Auto-redirect ke halaman status setelah state berubah menjadi LUNAS
    useEffect(() => {
        if (localState !== 'paid') {
            return;
        }

        if (redirectCountdown <= 0) {
            router.visit(`/order/status/${order.order_number}`, {
                replace: true,
            });
            return;
        }

        const timer = setTimeout(() => {
            setRedirectCountdown((prev) => prev - 1);
        }, 1000);

        return () => clearTimeout(timer);
    }, [localState, redirectCountdown, order.order_number]);

    // Polling ringan setiap 2.5 detik ke GET /order/payment-status/{order_number}
    useEffect(() => {
        if (localState !== 'paying') {
            return;
        }

        let cancelled = false;

        const pollStatus = async () => {
            try {
                const res = await fetch(
                    `/order/payment-status/${encodeURIComponent(order.order_number)}`,
                    {
                        method: 'GET',
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    },
                );
                if (!res.ok || cancelled) return;

                const data = await res.json().catch(() => null);
                if (!data || cancelled) return;

                if (data.is_paid === true) {
                    triggerPaidTransition();
                    return;
                }

                if (data.latest_payment) {
                    setActiveSession(data.latest_payment);
                    if (
                        data.latest_payment.status === 'expired' ||
                        data.latest_payment.status === 'failed' ||
                        data.latest_payment.is_expired === true
                    ) {
                        setLocalState('expired');
                    }
                } else if (data.payment_status === 'failed') {
                    setLocalState('expired');
                }
            } catch {
                // Abaikan error jaringan sesaat saat polling
            }
        };

        const interval = setInterval(() => {
            void pollStatus();
        }, 2500);

        return () => {
            cancelled = true;
            clearInterval(interval);
        };
    }, [localState, order.order_number, triggerPaidTransition]);

    const handleCheckPaymentStatus = useCallback(
        async (silentIfPending = false) => {
            if (isCheckingPayment) return;
            setIsCheckingPayment(true);

            try {
                const response = await fetch(
                    `/order/sync-payment/${encodeURIComponent(order.order_number)}`,
                    {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: getCsrfHeaders(),
                    },
                );
                const data = await response.json().catch(() => null);
                const message =
                    typeof data?.message === 'string' && data.message !== ''
                        ? data.message
                        : response.ok
                          ? 'Status pembayaran telah diperiksa.'
                          : 'Gagal memeriksa status pembayaran QRIS.';

                if (
                    data?.status === 'paid' ||
                    data?.status === 'already_paid' ||
                    data?.payment_status === 'paid'
                ) {
                    triggerPaidTransition();
                    return;
                }

                if (data?.status === 'expired' || data?.status === 'failed') {
                    setLocalState('expired');
                    toast.error(message);
                    return;
                }

                if (!silentIfPending) {
                    if (data?.status_type === 'info') {
                        toast.info(message);
                    } else {
                        toast.error(message);
                    }
                }
            } catch {
                if (!silentIfPending) {
                    toast.error(
                        'Gagal menghubungi server untuk memeriksa status pembayaran.',
                    );
                }
            } finally {
                setIsCheckingPayment(false);
            }
        },
        [isCheckingPayment, order.order_number, triggerPaidTransition],
    );

    // Dengarkan sinyal same-origin postMessage dari Return URL (/checkout/success) atau Cancel URL (/checkout/cancel) bila terbuka di dalam iframe
    useEffect(() => {
        if (typeof window === 'undefined') return;

        const onMessage = (event: MessageEvent) => {
            if (event.origin !== window.location.origin) {
                return;
            }
            const payload = event.data;
            if (!payload || payload.type !== PAYMENT_RESULT_MESSAGE_TYPE) {
                return;
            }

            if (payload.status === 'paid') {
                triggerPaidTransition();
            } else if (
                payload.status === 'success' ||
                payload.status === 'pending_verification'
            ) {
                void handleCheckPaymentStatus(true);
            } else if (payload.status === 'expired') {
                setLocalState('expired');
                toast.warning(
                    'Sesi pembayaran QRIS telah berakhir. Anda dapat membuat kode QRIS baru.',
                );
            } else if (
                payload.status === 'cancel' ||
                payload.status === 'cancelled' ||
                payload.status === 'failed'
            ) {
                setLocalState('cancelled');
                toast.info(
                    'Pembayaran belum diselesaikan. Anda dapat mencoba lagi atau bayar tunai di kasir.',
                );
            }
        };

        window.addEventListener('message', onMessage);
        return () => window.removeEventListener('message', onMessage);
    }, [handleCheckPaymentStatus, triggerPaidTransition]);

    const handleRegenerateQris = () => {
        if (isGeneratingQris) return;
        setIsGeneratingQris(true);

        router.post(
            `/order/switch-payment-method/${order.order_number}`,
            { payment_method: 'qris' },
            {
                preserveScroll: false,
                onSuccess: () => {
                    toast.success('Tagihan QRIS baru siap dibayar.');
                },
                onError: (errors) => {
                    const firstErr = Object.values(errors)[0];
                    toast.error(
                        typeof firstErr === 'string' && firstErr !== ''
                            ? firstErr
                            : 'Gagal membuat tagihan QRIS baru. Silakan coba lagi.',
                    );
                },
                onFinish: () => {
                    setIsGeneratingQris(false);
                },
            },
        );
    };

    const handleSwitchToCash = () => {
        if (isSwitchingCash) return;
        setIsSwitchingCash(true);

        router.post(
            `/order/switch-payment-method/${order.order_number}`,
            { payment_method: 'cash' },
            {
                onError: (errors) => {
                    const firstErr = Object.values(errors)[0];
                    toast.error(
                        typeof firstErr === 'string' && firstErr !== ''
                            ? firstErr
                            : 'Gagal mengalihkan metode ke Tunai di Kasir.',
                    );
                },
                onFinish: () => {
                    setIsSwitchingCash(false);
                },
            },
        );
    };

    const copyOrderNumber = () => {
        void navigator.clipboard.writeText(order.order_number);
        toast.success('Nomor pesanan disalin ke clipboard!');
    };

    const paymentSummary = getOrderPaymentSummary(order);
    const amountDue =
        paymentSummary.unpaidBalance > 0
            ? paymentSummary.unpaidBalance
            : parseFloat(order.total_amount) || 0;
    const activeItems = order.items.filter((it) => it.status !== 'rejected');

    return (
        <>
            <Head
                title={`Pembayaran QRIS #${order.order_number} • SIDE LINE`}
            />

            <div className="flex min-h-screen items-start justify-center bg-[#141413] font-sans selection:bg-[#C52828] selection:text-white md:py-6">
                <div className="relative flex min-h-screen w-full max-w-md flex-col overflow-x-hidden bg-[#FAF8F4] pb-10 shadow-2xl sm:max-w-lg md:min-h-[92vh] md:rounded-2xl md:border-[8px] md:border-[#242321]">
                    {/* Top Sticky Header */}
                    <header className="sticky top-0 z-20 flex items-center justify-between gap-2 border-b border-[#EBE5DC] bg-[#FAF8F4]/95 px-4 py-3 backdrop-blur-xs">
                        <Link
                            href={`/order/status/${order.order_number}`}
                            className="inline-flex shrink-0 items-center gap-1.5 rounded-lg border border-[#E6DFD3] bg-[#F3EFE6] px-3 py-1.5 text-[11px] leading-none font-semibold whitespace-nowrap text-[#1A1A1A] transition hover:bg-[#EAE3D5]"
                        >
                            <ArrowLeft weight="bold" className="size-3.5" />
                            <span>Status &amp; Nota</span>
                        </Link>

                        <div className="flex items-center gap-1.5">
                            {localState === 'paying' &&
                                remainingSeconds !== null && (
                                    <span
                                        className={cn(
                                            'inline-flex items-center gap-1 rounded-[4px] border px-2 py-1.5 text-[10px] leading-none font-bold tabular-nums',
                                            remainingSeconds <= 120
                                                ? 'border-[#F5C6C4] bg-[#FDECEB] text-[#C52828]'
                                                : 'border-[#F3D9B1] bg-[#FFF3E0] text-[#9A5B13]',
                                        )}
                                    >
                                        <Clock
                                            weight="bold"
                                            className="size-3"
                                        />
                                        <span>
                                            {remainingSeconds > 0
                                                ? formatCountdown(
                                                      remainingSeconds,
                                                  )
                                                : 'Habis'}
                                        </span>
                                    </span>
                                )}

                            <span className="rounded-[4px] bg-[#1A1A1A] px-2.5 py-1.5 text-[10px] leading-none font-bold whitespace-nowrap text-white">
                                MEJA {order.table.table_number}
                            </span>
                        </div>
                    </header>

                    <main className="flex-1 space-y-4 p-4 sm:p-5">
                        {/* STATE 1: PEMBAYARAN BERHASIL TERKONFIRMASI (IN-APP) */}
                        {localState === 'paid' ? (
                            <div className="space-y-4 rounded-2xl border border-emerald-200 bg-[#FFFDFB] p-6 text-center shadow-[0_4px_18px_rgba(16,185,129,0.08)]">
                                <div className="mx-auto flex size-16 items-center justify-center rounded-full bg-emerald-600 text-white shadow-md">
                                    <CheckCircle
                                        weight="fill"
                                        className="size-9"
                                    />
                                </div>

                                <div className="space-y-1.5">
                                    <span className="inline-block rounded-[4px] border border-emerald-200 bg-emerald-50 px-3 py-1 text-[11px] font-bold text-emerald-700">
                                        PEMBAYARAN LUNAS
                                    </span>
                                    <h1 className="text-lg font-extrabold text-[#1A1A1A]">
                                        Terima Kasih, {order.customer_name}!
                                    </h1>
                                    <p className="mx-auto max-w-xs text-xs leading-relaxed text-[#6E6A64]">
                                        Pembayaran QRIS Anda telah terverifikasi
                                        otomatis. Pesanan langsung diteruskan ke
                                        barista untuk diracik.
                                    </p>
                                </div>

                                <div className="space-y-2 rounded-xl border border-[#E8E2D9] bg-[#FAF8F4] p-4 text-left text-xs">
                                    <div className="flex items-center justify-between">
                                        <span className="text-[#6E6A64]">
                                            No. Pesanan
                                        </span>
                                        <span className="font-mono font-bold text-[#1A1A1A]">
                                            #{order.order_number}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between">
                                        <span className="text-[#6E6A64]">
                                            Meja
                                        </span>
                                        <span className="font-bold text-[#1A1A1A]">
                                            Meja {order.table.table_number}
                                        </span>
                                    </div>
                                    <div className="flex items-center justify-between border-t border-dashed border-[#E6DFD3] pt-2 text-sm font-extrabold">
                                        <span>Total Lunas</span>
                                        <span className="text-[#C52828] tabular-nums">
                                            {formatRupiah(order.total_amount)}
                                        </span>
                                    </div>
                                </div>

                                <div className="space-y-2 pt-1">
                                    <Link
                                        href={`/order/status/${order.order_number}`}
                                        replace
                                        className="flex h-11 w-full items-center justify-center rounded-xl bg-[#C52828] text-xs font-bold text-white shadow-[0_6px_18px_rgba(197,40,40,0.28)] transition hover:bg-[#B02222]"
                                    >
                                        Pantau Progres Barista Sekarang
                                    </Link>
                                    <p className="text-[11px] text-[#8C857B] tabular-nums">
                                        Otomatis membuka halaman status dalam{' '}
                                        <strong>
                                            {redirectCountdown} detik
                                        </strong>
                                        ...
                                    </p>
                                </div>
                            </div>
                        ) : (
                            <>
                                {/* KARTU RINGKASAN TAGIHAN & ACCORDION MENU */}
                                <div className="rounded-xl border border-[#E8E2D9] bg-[#FFFDFB] p-4 shadow-[0_2px_10px_rgba(26,26,26,0.03)]">
                                    <div className="flex items-start justify-between gap-3">
                                        <div>
                                            <span className="block text-[10px] font-bold tracking-wider text-[#8C857B] uppercase">
                                                {paymentSummary.hasPartialFollowup
                                                    ? 'Sisa Tagihan Menu Tambahan'
                                                    : 'Total Tagihan QRIS'}
                                            </span>
                                            <div className="mt-0.5 text-[22px] leading-tight font-black text-[#C52828] tabular-nums">
                                                {formatRupiah(amountDue)}
                                            </div>
                                        </div>

                                        <div className="text-right">
                                            <div className="flex items-center justify-end gap-1 font-mono text-xs font-bold text-[#1A1A1A]">
                                                <span>
                                                    #{order.order_number}
                                                </span>
                                                <button
                                                    type="button"
                                                    onClick={copyOrderNumber}
                                                    className="cursor-pointer text-[#8C857B] transition hover:text-[#1A1A1A]"
                                                    title="Salin nomor pesanan"
                                                >
                                                    <Copy
                                                        weight="bold"
                                                        className="size-3.5"
                                                    />
                                                </button>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setShowOrderDetails(
                                                        (prev) => !prev,
                                                    )
                                                }
                                                className="mt-1 inline-flex cursor-pointer items-center gap-1 text-[11px] font-semibold text-[#4A2C18] hover:text-[#C52828]"
                                            >
                                                <Receipt
                                                    weight="duotone"
                                                    className="size-3.5"
                                                />
                                                <span>
                                                    {activeItems.reduce(
                                                        (acc, it) =>
                                                            acc + it.quantity,
                                                        0,
                                                    )}{' '}
                                                    item •{' '}
                                                    {showOrderDetails
                                                        ? 'Tutup'
                                                        : 'Rincian'}
                                                </span>
                                                {showOrderDetails ? (
                                                    <CaretUp
                                                        weight="bold"
                                                        className="size-3"
                                                    />
                                                ) : (
                                                    <CaretDown
                                                        weight="bold"
                                                        className="size-3"
                                                    />
                                                )}
                                            </button>
                                        </div>
                                    </div>

                                    {activeSession?.gateway_reference_id && (
                                        <div className="mt-2.5 flex items-center justify-between border-t border-dashed border-[#EBE5DC] pt-2 text-[10.5px] text-[#6E6A64]">
                                            <span>
                                                Pemesan:{' '}
                                                <strong className="text-[#1A1A1A]">
                                                    {order.customer_name}
                                                </strong>
                                            </span>
                                            <span className="font-mono">
                                                Ref:{' '}
                                                <strong className="text-[#3F3A34]">
                                                    {
                                                        activeSession.gateway_reference_id
                                                    }
                                                </strong>
                                            </span>
                                        </div>
                                    )}

                                    {showOrderDetails && (
                                        <div className="mt-3 space-y-2 border-t border-[#EBE5DC] pt-3 text-xs">
                                            {activeItems.map((item) => (
                                                <div
                                                    key={item.id}
                                                    className="flex items-start justify-between gap-2"
                                                >
                                                    <div className="min-w-0">
                                                        <span className="font-bold text-[#1A1A1A]">
                                                            {item.quantity}x{' '}
                                                            {item.menu_name}
                                                        </span>
                                                        {item.options.length >
                                                            0 && (
                                                            <p className="text-[10.5px] text-[#6E6A64]">
                                                                {item.options
                                                                    .map(
                                                                        (o) =>
                                                                            o.option_name,
                                                                    )
                                                                    .join(', ')}
                                                            </p>
                                                        )}
                                                    </div>
                                                    <span className="shrink-0 font-semibold text-[#3F3A34] tabular-nums">
                                                        {formatRupiah(
                                                            item.total_price,
                                                        )}
                                                    </span>
                                                </div>
                                            ))}

                                            {paymentSummary.hasPartialFollowup && (
                                                <div className="space-y-1 border-t border-dashed border-[#E6DFD3] pt-2 text-[11px]">
                                                    <div className="flex justify-between font-semibold text-emerald-700">
                                                        <span>
                                                            Sudah Dibayar
                                                            Sebelumnya
                                                        </span>
                                                        <span className="tabular-nums">
                                                            {formatRupiah(
                                                                paymentSummary.settledAmount,
                                                            )}
                                                        </span>
                                                    </div>
                                                    <div className="flex justify-between font-bold text-[#C52828]">
                                                        <span>
                                                            Sisa Tagihan Ini
                                                        </span>
                                                        <span className="tabular-nums">
                                                            {formatRupiah(
                                                                amountDue,
                                                            )}
                                                        </span>
                                                    </div>
                                                </div>
                                            )}
                                        </div>
                                    )}
                                </div>

                                {/* STATE 2: EXPIRED / CANCELLED RECOVERY CARD */}
                                {localState === 'expired' ||
                                localState === 'cancelled' ||
                                !activeSession ? (
                                    <div className="space-y-3.5 rounded-2xl border-[1.5px] border-[#C52828] bg-[#FFFDFB] p-5 text-center shadow-[0_4px_16px_rgba(197,40,40,0.06)]">
                                        <div className="mx-auto flex size-14 items-center justify-center rounded-full border border-[#F5C6C4] bg-[#FDECEB] text-[#C52828]">
                                            <WarningCircle
                                                weight="duotone"
                                                className="size-7"
                                            />
                                        </div>

                                        <div className="space-y-1">
                                            <span className="inline-block rounded-[4px] bg-[#FDECEB] px-2.5 py-0.5 text-[10px] font-bold text-[#C52828]">
                                                {localState === 'cancelled'
                                                    ? 'PEMBAYARAN BELUM SELESAI'
                                                    : 'SESI QRIS KEDALUWARSA'}
                                            </span>
                                            <h2 className="text-base font-extrabold text-[#1A1A1A]">
                                                {localState === 'cancelled'
                                                    ? 'Pembayaran Dibatalkan'
                                                    : 'Waktu Pembayaran QRIS Habis'}
                                            </h2>
                                            <p className="mx-auto max-w-xs text-xs leading-relaxed text-[#6E6A64]">
                                                Pesanan Anda tetap tersimpan
                                                aman. Anda dapat membuat tagihan
                                                QRIS baru langsung di sini atau
                                                beralih ke pembayaran tunai di
                                                kasir.
                                            </p>
                                        </div>

                                        <div className="space-y-2 pt-1">
                                            {paymentPolicy.allow_digital && (
                                                <button
                                                    type="button"
                                                    disabled={isGeneratingQris}
                                                    onClick={
                                                        handleRegenerateQris
                                                    }
                                                    className="flex h-11 w-full cursor-pointer items-center justify-center gap-2 rounded-xl bg-[#C52828] px-4 text-xs font-bold text-white shadow-[0_4px_14px_rgba(197,40,40,0.28)] transition hover:bg-[#B02222] disabled:opacity-50"
                                                >
                                                    <QrCode
                                                        weight="bold"
                                                        className="size-4"
                                                    />
                                                    <span>
                                                        {isGeneratingQris
                                                            ? 'Menyiapkan QRIS Baru...'
                                                            : 'Buat Tagihan QRIS Baru'}
                                                    </span>
                                                </button>
                                            )}

                                            {paymentPolicy.allow_cash && (
                                                <button
                                                    type="button"
                                                    disabled={isSwitchingCash}
                                                    onClick={handleSwitchToCash}
                                                    className="flex h-10 w-full cursor-pointer items-center justify-center gap-2 rounded-xl border border-[#E6DFD3] bg-[#F3EFE6] px-4 text-xs font-bold text-[#4A2C18] transition hover:bg-[#EAE3D5] disabled:opacity-50"
                                                >
                                                    <Money
                                                        weight="bold"
                                                        className="size-4"
                                                    />
                                                    <span>
                                                        {isSwitchingCash
                                                            ? 'Mengalihkan...'
                                                            : 'Alihkan ke Tunai di Kasir'}
                                                    </span>
                                                </button>
                                            )}

                                            <button
                                                type="button"
                                                disabled={isCheckingPayment}
                                                onClick={() =>
                                                    void handleCheckPaymentStatus(
                                                        false,
                                                    )
                                                }
                                                className="flex h-9 w-full cursor-pointer items-center justify-center gap-1.5 rounded-xl border border-emerald-200 bg-emerald-50/80 px-3 text-[11.5px] font-bold text-emerald-800 transition hover:bg-emerald-100 disabled:cursor-wait disabled:opacity-60"
                                            >
                                                <ArrowsClockwise
                                                    weight="bold"
                                                    className={cn(
                                                        'size-3.5 text-emerald-700',
                                                        isCheckingPayment &&
                                                            'animate-spin',
                                                    )}
                                                />
                                                <span>
                                                    {isCheckingPayment
                                                        ? 'Memverifikasi ke FCGateway...'
                                                        : 'Sudah Terlanjur Bayar? Cek Status'}
                                                </span>
                                            </button>
                                        </div>
                                    </div>
                                ) : (
                                    /* STATE 3: PANEL PEMBAYARAN QRIS IN-APP AKTIF */
                                    <>
                                        <InAppPaymentPanel
                                            orderNumber={order.order_number}
                                            amountDue={amountDue}
                                            session={activeSession}
                                            formatRupiah={formatRupiah}
                                        />

                                        {/* Live Status Monitor & Quick Controls */}
                                        <div className="space-y-2.5">
                                            <div className="flex items-center justify-center gap-2 rounded-xl border border-[#EBE5DC] bg-[#F3EFE6] px-3.5 py-2.5 text-[11px] font-medium text-[#5E5850]">
                                                <ArrowsClockwise
                                                    weight="bold"
                                                    className="size-3.5 animate-spin text-[#C52828]"
                                                />
                                                <span>
                                                    Memantau pembayaran secara
                                                    otomatis (
                                                    {paymentGateway?.label ??
                                                        activeSession.gateway_label}
                                                    )
                                                </span>
                                            </div>

                                            <div
                                                className={cn(
                                                    'grid gap-2',
                                                    paymentPolicy.allow_cash
                                                        ? 'grid-cols-2'
                                                        : 'grid-cols-1',
                                                )}
                                            >
                                                <button
                                                    type="button"
                                                    disabled={isCheckingPayment}
                                                    onClick={() =>
                                                        void handleCheckPaymentStatus(
                                                            false,
                                                        )
                                                    }
                                                    className="flex h-10 cursor-pointer items-center justify-center gap-1.5 rounded-xl border border-emerald-200 bg-emerald-50 px-3 text-xs font-bold text-emerald-800 transition hover:bg-emerald-100 disabled:cursor-wait disabled:opacity-60"
                                                >
                                                    <ArrowsClockwise
                                                        weight="bold"
                                                        className={cn(
                                                            'size-3.5 text-emerald-700',
                                                            isCheckingPayment &&
                                                                'animate-spin',
                                                        )}
                                                    />
                                                    <span>
                                                        {isCheckingPayment
                                                            ? 'Mengecek...'
                                                            : 'Sudah Bayar? Cek'}
                                                    </span>
                                                </button>

                                                {paymentPolicy.allow_cash && (
                                                    <button
                                                        type="button"
                                                        disabled={
                                                            isSwitchingCash
                                                        }
                                                        onClick={
                                                            handleSwitchToCash
                                                        }
                                                        className="flex h-10 cursor-pointer items-center justify-center gap-1.5 rounded-xl border border-[#E6DFD3] bg-[#FFFDFB] px-3 text-xs font-bold text-[#4A2C18] transition hover:bg-[#F3EFE6] disabled:opacity-50"
                                                    >
                                                        <Money
                                                            weight="bold"
                                                            className="size-4"
                                                        />
                                                        <span>
                                                            {isSwitchingCash
                                                                ? 'Mengalihkan...'
                                                                : 'Ganti Tunai'}
                                                        </span>
                                                    </button>
                                                )}
                                            </div>
                                        </div>
                                    </>
                                )}
                            </>
                        )}
                    </main>
                </div>
            </div>
        </>
    );
}
