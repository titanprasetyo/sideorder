import {
    ArrowClockwise,
    ArrowSquareOut,
    DownloadSimple,
    QrCode,
    ShieldCheck,
    WarningCircle,
} from '@phosphor-icons/react';
import QRCode from 'qrcode';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

import { downloadDataUrlSafely } from '@/lib/safe-download';
import { cn } from '@/lib/utils';

export const PAYMENT_RESULT_MESSAGE_TYPE = 'SIDEORDER_PAYMENT_RESULT';
export const LAST_PAYMENT_ORDER_STORAGE_KEY = 'sideorder_last_payment_order';

export interface CustomerPaymentSession {
    payment_reference: string;
    gateway: string;
    gateway_label: string;
    method: string;
    channel: string;
    type: string;
    amount: number;
    fee_amount: number;
    status: string;
    is_expired: boolean;
    gateway_reference_id: string | null;
    short_code: string | null;
    checkout_url: string | null;
    embed_url: string | null;
    external_url?: string | null;
    qr_string: string | null;
    qr_image_url: string | null;
    expired_at: string | null;
    paid_at: string | null;
}

interface InAppPaymentPanelProps {
    orderNumber: string;
    amountDue: number;
    session: CustomerPaymentSession;
    formatRupiah: (amount: number | string) => string;
}

const SUPPORTED_WALLETS = ['GoPay', 'DANA', 'OVO', 'ShopeePay', 'm-Banking'];

export default function InAppPaymentPanel({
    orderNumber,
    amountDue,
    session,
    formatRupiah,
}: InAppPaymentPanelProps) {
    const [qrDataUrl, setQrDataUrl] = useState<string | null>(null);
    const [qrRenderError, setQrRenderError] = useState(false);
    const [imageLoadError, setImageLoadError] = useState(false);
    const [iframeLoaded, setIframeLoaded] = useState(false);
    const [iframeSlowWarning, setIframeSlowWarning] = useState(false);
    const [iframeKey, setIframeKey] = useState(0);
    const [isDownloadingQr, setIsDownloadingQr] = useState(false);

    const hasNativeQrString = Boolean(session.qr_string && !qrRenderError);
    const hasDirectQrImage = Boolean(
        !hasNativeQrString && session.qr_image_url && !imageLoadError,
    );
    const embedSrc = session.embed_url;
    const externalFallbackUrl =
        session.external_url || session.embed_url || session.checkout_url;

    // Render QRIS string (EMVCo) ke PNG Data URL beresolusi tajam bila FCGateway mengirim qr_string/dynamic_qris
    useEffect(() => {
        if (!session.qr_string) {
            setQrDataUrl(null);
            setQrRenderError(false);
            return;
        }

        let cancelled = false;
        setQrRenderError(false);

        QRCode.toDataURL(session.qr_string, {
            width: 512,
            margin: 2,
            errorCorrectionLevel: 'M',
            color: {
                dark: '#1A1A1A',
                light: '#FFFFFF',
            },
        })
            .then((url) => {
                if (!cancelled) {
                    setQrDataUrl(url);
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setQrRenderError(true);
                }
            });

        return () => {
            cancelled = true;
        };
    }, [session.qr_string]);

    // Reset state loader saat URL embed berubah atau user klik muat ulang frame
    useEffect(() => {
        setIframeLoaded(false);
        setIframeSlowWarning(false);

        if (hasNativeQrString || hasDirectQrImage || !embedSrc) {
            return;
        }

        const slowTimer = setTimeout(() => {
            setIframeSlowWarning(true);
        }, 6500);

        return () => clearTimeout(slowTimer);
    }, [embedSrc, hasDirectQrImage, hasNativeQrString, iframeKey]);

    const handleDownloadQr = async () => {
        if (!qrDataUrl || isDownloadingQr) {
            return;
        }

        setIsDownloadingQr(true);
        try {
            await downloadDataUrlSafely(
                qrDataUrl,
                `QRIS-SIDELINE-${orderNumber}.png`,
            );
            toast.success(
                'Gambar QRIS berhasil disimpan! Anda dapat mengunggahnya di aplikasi e-wallet/m-Banking.',
            );
        } catch {
            toast.error(
                'Gagal menyimpan gambar QRIS. Silakan screenshot layar.',
            );
        } finally {
            setIsDownloadingQr(false);
        }
    };

    const handleReloadFrame = () => {
        setIframeKey((prev) => prev + 1);
    };

    const activeMode: 'native' | 'image' | 'embedded' | 'unavailable' =
        hasNativeQrString
            ? 'native'
            : hasDirectQrImage
              ? 'image'
              : embedSrc
                ? 'embedded'
                : 'unavailable';

    return (
        <div className="overflow-hidden rounded-2xl border-[1.5px] border-[#C52828]/85 bg-[#FFFDFB] shadow-[0_6px_22px_rgba(197,40,40,0.08)]">
            {/* Header Strip Bermerek SideOrder */}
            <div className="flex items-center justify-between gap-2 border-b border-[#E6DFD3] bg-[#F3EFE6] px-4 py-3">
                <div className="flex min-w-0 items-center gap-2.5">
                    <div className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-[#C52828] text-white shadow-xs">
                        <QrCode weight="bold" className="size-4.5" />
                    </div>
                    <div className="min-w-0">
                        <h2 className="truncate text-[13px] leading-tight font-extrabold text-[#1A1A1A]">
                            {activeMode === 'embedded'
                                ? 'Pembayaran QRIS (In-App)'
                                : 'Scan QRIS SideOrder'}
                        </h2>
                        <p className="truncate text-[10.5px] text-[#6E6A64]">
                            {activeMode === 'embedded'
                                ? 'Selesaikan langsung di halaman SideOrder'
                                : 'Scan menggunakan aplikasi e-wallet atau m-Banking'}
                        </p>
                    </div>
                </div>
                <span className="inline-flex shrink-0 items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-[10px] font-bold text-emerald-700">
                    <span className="size-1.5 animate-pulse rounded-full bg-emerald-500" />
                    Live
                </span>
            </div>

            {/* MODE 1: NATIVE QRIS CANVAS */}
            {activeMode === 'native' && (
                <div className="space-y-3.5 p-5 text-center">
                    <div className="mx-auto inline-flex flex-col items-center rounded-2xl border-2 border-[#E8E2D9] bg-white p-3.5 shadow-xs">
                        {qrDataUrl ? (
                            <img
                                src={qrDataUrl}
                                alt={`Kode QRIS Pesanan ${orderNumber}`}
                                className="size-56 rounded-lg object-contain sm:size-60"
                            />
                        ) : (
                            <div className="flex size-56 items-center justify-center rounded-lg bg-[#FAF8F4] text-xs font-semibold text-[#8C857B]">
                                Menyiapkan kode QRIS...
                            </div>
                        )}
                        <div className="mt-2.5 flex w-full items-center justify-between gap-2 border-t border-dashed border-[#E6DFD3] pt-2 text-[10.5px] font-bold text-[#4A2C18]">
                            <span>QRIS • CAFÉ SIDE LINE</span>
                            <span className="font-mono text-[#C52828] tabular-nums">
                                {formatRupiah(amountDue)}
                            </span>
                        </div>
                    </div>

                    {qrDataUrl && (
                        <button
                            type="button"
                            disabled={isDownloadingQr}
                            onClick={() => void handleDownloadQr()}
                            className="inline-flex h-9 w-full cursor-pointer items-center justify-center gap-1.5 rounded-xl border border-[#E6DFD3] bg-[#F3EFE6] px-4 text-xs font-bold text-[#1A1A1A] transition hover:bg-[#EAE3D5] disabled:opacity-60"
                        >
                            <DownloadSimple
                                weight="bold"
                                className="size-4 text-[#C52828]"
                            />
                            <span>
                                {isDownloadingQr
                                    ? 'Menyimpan QRIS...'
                                    : 'Simpan Gambar QRIS ke Galeri'}
                            </span>
                        </button>
                    )}

                    <div className="flex flex-wrap items-center justify-center gap-1.5">
                        {SUPPORTED_WALLETS.map((wallet) => (
                            <span
                                key={wallet}
                                className="rounded-md border border-[#E8E2D9] bg-[#FAF8F4] px-2 py-0.5 text-[10px] font-semibold text-[#5E5850]"
                            >
                                {wallet}
                            </span>
                        ))}
                    </div>
                </div>
            )}

            {/* MODE 2: DIRECT QR IMAGE URL */}
            {activeMode === 'image' && session.qr_image_url && (
                <div className="space-y-3.5 p-5 text-center">
                    <div className="mx-auto inline-flex flex-col items-center rounded-2xl border-2 border-[#E8E2D9] bg-white p-3.5 shadow-xs">
                        <img
                            src={session.qr_image_url}
                            alt={`Kode QRIS Pesanan ${orderNumber}`}
                            onError={() => setImageLoadError(true)}
                            className="size-56 rounded-lg object-contain sm:size-60"
                        />
                        <div className="mt-2.5 flex w-full items-center justify-between gap-2 border-t border-dashed border-[#E6DFD3] pt-2 text-[10.5px] font-bold text-[#4A2C18]">
                            <span>QRIS • CAFÉ SIDE LINE</span>
                            <span className="font-mono text-[#C52828] tabular-nums">
                                {formatRupiah(amountDue)}
                            </span>
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center justify-center gap-1.5">
                        {SUPPORTED_WALLETS.map((wallet) => (
                            <span
                                key={wallet}
                                className="rounded-md border border-[#E8E2D9] bg-[#FAF8F4] px-2 py-0.5 text-[10px] font-semibold text-[#5E5850]"
                            >
                                {wallet}
                            </span>
                        ))}
                    </div>
                </div>
            )}

            {/* MODE 3: EMBEDDED IN-APP SNAP CHECKOUT FRAME */}
            {activeMode === 'embedded' && embedSrc && (
                <div className="space-y-2.5 bg-[#FAF8F4] p-3">
                    <div className="relative overflow-hidden rounded-xl border border-[#E4DDD1] bg-white shadow-inner">
                        {!iframeLoaded && (
                            <div className="absolute inset-0 z-10 flex flex-col items-center justify-center gap-3 bg-[#FFFDFB] p-6 text-center">
                                <div className="size-9 animate-spin rounded-full border-3 border-[#F3EFE6] border-t-[#C52828]" />
                                <div className="space-y-1">
                                    <p className="text-xs font-bold text-[#1A1A1A]">
                                        Memuat Panel Pembayaran QRIS...
                                    </p>
                                    <p className="text-[11px] text-[#6E6A64]">
                                        Menyiapkan kode QRIS untuk Pesanan #
                                        {orderNumber}
                                    </p>
                                </div>
                                {iframeSlowWarning && externalFallbackUrl && (
                                    <div className="mt-1 space-y-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-left text-[11px] text-amber-950">
                                        <p className="font-semibold">
                                            Panel membutuhkan waktu lebih lama
                                            atau dibatasi browser Anda.
                                        </p>
                                        <div className="flex flex-wrap gap-2">
                                            <button
                                                type="button"
                                                onClick={handleReloadFrame}
                                                className="inline-flex cursor-pointer items-center gap-1 rounded-lg border border-amber-300 bg-white px-2.5 py-1 text-[11px] font-bold text-amber-900 hover:bg-amber-100"
                                            >
                                                <ArrowClockwise
                                                    weight="bold"
                                                    className="size-3.5"
                                                />
                                                Muat Ulang
                                            </button>
                                            <a
                                                href={externalFallbackUrl}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="inline-flex items-center gap-1 rounded-lg bg-[#C52828] px-2.5 py-1 text-[11px] font-bold text-white hover:bg-[#B02222]"
                                            >
                                                <ArrowSquareOut
                                                    weight="bold"
                                                    className="size-3.5"
                                                />
                                                Buka di Layar Penuh
                                            </a>
                                        </div>
                                    </div>
                                )}
                            </div>
                        )}

                        <iframe
                            key={iframeKey}
                            src={embedSrc}
                            title={`Pembayaran QRIS SideOrder ${orderNumber}`}
                            onLoad={() => {
                                setIframeLoaded(true);
                                setIframeSlowWarning(false);
                            }}
                            allow="payment; clipboard-write"
                            className={cn(
                                'h-[520px] w-full border-0 bg-white transition-opacity duration-300 sm:h-[560px]',
                                iframeLoaded ? 'opacity-100' : 'opacity-0',
                            )}
                        />
                    </div>

                    {/* Subtle Fallback Strip */}
                    <div className="flex flex-wrap items-center justify-between gap-2 px-1 text-[11px] text-[#6E6A64]">
                        <span className="inline-flex items-center gap-1 font-medium">
                            <ShieldCheck
                                weight="fill"
                                className="size-3.5 text-emerald-600"
                            />
                            <span>
                                Terenkripsi • Status lunas terdeteksi otomatis
                            </span>
                        </span>

                        <div className="flex items-center gap-2.5">
                            <button
                                type="button"
                                onClick={handleReloadFrame}
                                className="inline-flex cursor-pointer items-center gap-1 font-semibold text-[#4A2C18] transition hover:text-[#1A1A1A]"
                            >
                                <ArrowClockwise
                                    weight="bold"
                                    className="size-3"
                                />
                                <span>Muat Ulang</span>
                            </button>
                            {externalFallbackUrl && (
                                <a
                                    href={externalFallbackUrl}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="inline-flex items-center gap-1 font-bold text-[#C52828] hover:underline"
                                >
                                    <span>Layar Penuh</span>
                                    <ArrowSquareOut
                                        weight="bold"
                                        className="size-3"
                                    />
                                </a>
                            )}
                        </div>
                    </div>
                </div>
            )}

            {/* MODE 4: UNAVAILABLE */}
            {activeMode === 'unavailable' && (
                <div className="space-y-2 p-6 text-center">
                    <div className="mx-auto flex size-12 items-center justify-center rounded-full bg-[#FDECEB] text-[#C52828]">
                        <WarningCircle weight="duotone" className="size-6" />
                    </div>
                    <p className="text-xs font-bold text-[#1A1A1A]">
                        Tautan pembayaran QRIS belum tersedia.
                    </p>
                    <p className="text-[11px] text-[#6E6A64]">
                        Tekan tombol Buat Tagihan QRIS Baru di bawah atau
                        beralih ke Tunai di Kasir.
                    </p>
                </div>
            )}
        </div>
    );
}
