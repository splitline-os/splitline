<script setup lang="ts">
import { Battery, Cpu, Radio, ShieldCheck } from '@lucide/vue';
import { computed } from 'vue';
import MetricTile from '@/components/activities/MetricTile.vue';
import { formatNumber } from '@/lib/format';
import { isFiniteNumber } from '@/lib/units';
import type { ActivityDeviceItem, HrComparisonAudit } from '@/types/activity';

const CARD_CLASS =
    'rounded-lg border border-zinc-200/70 bg-[#f7f7f5]/70 p-3 dark:border-zinc-800/70 dark:bg-zinc-900/40';

const INTERNAL_SUBSYSTEM_ROLES = new Set([
    'accelerometer',
    'altimeter',
    'ant_ble_chip',
    'barometer',
    'barometric_pressure',
    'bluetooth_chip',
    'compass',
    'gnss',
    'gps',
    'gyroscope',
    'internal',
    'local_sensor',
    'magnetometer',
    'nfc',
    'optical_hr',
    'sensor_hub',
    'thermometer',
    'wifi',
    'wrist_hr',
]);

const props = withDefaults(
    defineProps<{
        hrAudit?: HrComparisonAudit | null;
        devices?: ActivityDeviceItem[];
    }>(),
    {
        hrAudit: null,
        devices: () => [],
    },
);

function formatDeviceRole(role: string): string {
    const map: Record<string, string> = {
        recorder: 'Head Unit / Watch',
        heart_rate: 'Heart Rate Monitor',
        optical_hr: 'Wrist HR',
        wrist_hr: 'Wrist HR',
        gps: 'GPS',
        gnss: 'GNSS',
        barometer: 'Barometer',
        accelerometer: 'Accelerometer',
        sensor_hub: 'Sensor Hub',
        local_sensor: 'Local Sensor',
        speed_cadence: 'Speed / Cadence',
        radar: 'Bike Radar',
        shifting: 'Electronic Shifting',
        fitness_equipment: 'Smart Trainer',
        light: 'Bike Light',
        power: 'Power Meter',
    };

    if (map[role]) {
        return map[role];
    }

    return role
        .split('_')
        .filter(Boolean)
        .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
        .join(' ');
}

function isInternalSubsystem(device: ActivityDeviceItem): boolean {
    const role = (device.device_role ?? '').toLowerCase();

    if (role === 'recorder') {
        return false;
    }

    const hasIdentifyingTelemetry =
        (device.serial_number !== null &&
            device.serial_number !== undefined &&
            String(device.serial_number).trim() !== '') ||
        isFiniteNumber(device.battery_pct) ||
        isFiniteNumber(device.battery_start_pct) ||
        isFiniteNumber(device.battery_end_pct) ||
        isFiniteNumber(device.battery_voltage) ||
        Boolean(device.battery_status) ||
        isFiniteNumber(device.dropout_rate_pct) ||
        isFiniteNumber(device.crank_length_mm) ||
        isFiniteNumber(device.wheel_size_mm);

    if (hasIdentifyingTelemetry) {
        return false;
    }

    if (INTERNAL_SUBSYSTEM_ROLES.has(role)) {
        return true;
    }

    return (device.source_type ?? '').toLowerCase() === 'local';
}

function formatFirmware(version: number | null | undefined): string | null {
    if (!isFiniteNumber(version) || version <= 0) {
        return null;
    }

    const normalized = Number.isInteger(version)
        ? String(version)
        : String(Number(version.toFixed(2)));

    return `v${normalized}`;
}

function batteryStatusBadgeClass(status: string | null | undefined): string {
    const normalized = status?.toLowerCase();

    if (normalized === 'critical' || normalized === 'low') {
        return 'border-rose-500/35 bg-rose-50 text-rose-700 dark:border-rose-500/30 dark:bg-rose-500/15 dark:text-rose-300';
    }

    if (normalized === 'ok') {
        return 'border-amber-500/35 bg-amber-50 text-amber-700 dark:border-amber-500/30 dark:bg-amber-500/15 dark:text-amber-300';
    }

    if (normalized === 'new' || normalized === 'good') {
        return 'border-emerald-500/35 bg-emerald-50 text-emerald-700 dark:border-emerald-500/30 dark:bg-emerald-500/15 dark:text-emerald-300';
    }

    return 'border-zinc-200 bg-zinc-100 text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300';
}

function dropoutToneClass(rate: number | null | undefined): string {
    if (!isFiniteNumber(rate)) {
        return 'text-zinc-500 dark:text-zinc-400';
    }

    if (rate >= 5) {
        return 'text-rose-700 dark:text-rose-400';
    }

    return rate >= 1
        ? 'text-amber-700 dark:text-amber-400'
        : 'text-emerald-700 dark:text-emerald-400';
}

function agreementToneClass(pct: number): string {
    if (pct >= 90) {
        return 'text-emerald-700 dark:text-emerald-400';
    }

    return pct >= 75
        ? 'text-amber-700 dark:text-amber-400'
        : 'text-rose-700 dark:text-rose-400';
}

const hrAuditTitle = computed<string>(() =>
    props.hrAudit?.primary_is_chest_strap
        ? 'Chest Strap vs Watch OHR'
        : 'Primary HR vs Watch OHR',
);

const primaryDeviceCards = computed(() =>
    props.devices
        .filter((d) => !isInternalSubsystem(d))
        .map((device, idx) => {
            const roleLabel = formatDeviceRole(device.device_role);
            const productName = device.product_name?.trim() || null;
            const title = productName ?? roleLabel;
            const manufacturer = device.manufacturer_name?.trim() || null;
            const firmware = formatFirmware(device.software_version);

            const metaParts: string[] = [];

            if (productName) {
                metaParts.push(roleLabel);
            }

            if (
                manufacturer &&
                (!productName ||
                    !productName
                        .toLowerCase()
                        .startsWith(manufacturer.toLowerCase()))
            ) {
                metaParts.push(manufacturer);
            }

            if (
                device.serial_number !== null &&
                device.serial_number !== undefined &&
                String(device.serial_number).trim() !== ''
            ) {
                metaParts.push(`SN ${device.serial_number}`);
            }

            if (firmware) {
                metaParts.push(firmware);
            }

            let batteryText: string | null = null;
            let batteryDrainText: string | null = null;

            if (
                isFiniteNumber(device.battery_start_pct) &&
                isFiniteNumber(device.battery_end_pct)
            ) {
                batteryText = `Battery ${Math.round(device.battery_start_pct)}% → ${Math.round(device.battery_end_pct)}%`;

                if (isFiniteNumber(device.battery_drain_pct)) {
                    batteryDrainText = `(−${Math.abs(Math.round(device.battery_drain_pct))}%)`;
                }
            } else if (isFiniteNumber(device.battery_pct)) {
                batteryText = `Battery ${Math.round(device.battery_pct)}%`;
            }

            const voltageText =
                isFiniteNumber(device.battery_voltage) &&
                device.battery_voltage > 0
                    ? `${formatNumber(device.battery_voltage, 2)} V`
                    : null;

            return {
                key: `device-${device.device_index ?? idx}-${device.device_role}`,
                isRecorder: device.device_role === 'recorder',
                title,
                subtitle:
                    metaParts.length > 0
                        ? metaParts.join(' · ')
                        : 'Connected sensor',
                batteryStatus: device.battery_status || null,
                batteryStatusClass: batteryStatusBadgeClass(
                    device.battery_status,
                ),
                batteryText,
                batteryDrainText,
                voltageText,
                crankText: isFiniteNumber(device.crank_length_mm)
                    ? `Crank ${formatNumber(device.crank_length_mm, 1)} mm`
                    : null,
                wheelText: isFiniteNumber(device.wheel_size_mm)
                    ? `Wheel ${formatNumber(device.wheel_size_mm, 0)} mm`
                    : null,
                dropoutText: isFiniteNumber(device.dropout_rate_pct)
                    ? `${formatNumber(device.dropout_rate_pct, 2)}% drop`
                    : null,
                dropoutClass: dropoutToneClass(device.dropout_rate_pct),
            };
        }),
);

const collapsedSubsystemsLabel = computed<string | null>(() => {
    const names = new Set<string>();

    for (const device of props.devices) {
        if (isInternalSubsystem(device)) {
            names.add(
                device.product_name?.trim() ||
                    formatDeviceRole(device.device_role),
            );
        }
    }

    if (names.size === 0) {
        return null;
    }

    return Array.from(names).join(', ');
});
</script>

<template>
    <div class="space-y-3">
        <div class="flex items-center gap-1.5">
            <ShieldCheck class="size-3.5 text-indigo-500" />
            <h3
                class="font-mono text-[11px] font-medium tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
            >
                Sensor Quality &amp; Connected Devices
            </h3>
        </div>

        <!-- HR Sensor Audit -->
        <div v-if="hrAudit" :class="CARD_CLASS">
            <div class="mb-2.5 flex items-center justify-between gap-2">
                <span
                    class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                >
                    {{ hrAuditTitle }}
                </span>
                <span
                    class="font-mono text-[10px] text-zinc-400 tabular-nums dark:text-zinc-500"
                >
                    {{ formatNumber(hrAudit.samples, 0) }} samples
                </span>
            </div>

            <div class="grid grid-cols-3 gap-2">
                <MetricTile
                    label="Mean Abs Diff"
                    :value="`${formatNumber(hrAudit.mean_abs_diff_bpm, 1)} bpm`"
                />
                <MetricTile
                    label="Max Diff"
                    :value="`${Math.round(hrAudit.max_diff_bpm)} bpm`"
                />
                <MetricTile
                    label="Within ±5 bpm"
                    :value="`${formatNumber(hrAudit.agreement_within_5bpm_pct, 1)}%`"
                    :value-class="
                        agreementToneClass(hrAudit.agreement_within_5bpm_pct)
                    "
                />
            </div>
        </div>

        <!-- Connected Hardware Cards -->
        <div
            v-if="primaryDeviceCards.length > 0"
            class="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-3"
        >
            <div
                v-for="device in primaryDeviceCards"
                :key="device.key"
                :class="CARD_CLASS"
            >
                <div class="flex items-start justify-between gap-2">
                    <div class="flex min-w-0 items-center gap-2">
                        <Cpu
                            v-if="device.isRecorder"
                            class="size-3.5 shrink-0 text-indigo-500"
                        />
                        <Radio v-else class="size-3.5 shrink-0 text-zinc-400" />
                        <div class="min-w-0">
                            <div
                                class="truncate font-mono text-[11px] font-semibold text-zinc-800 dark:text-zinc-200"
                            >
                                {{ device.title }}
                            </div>
                            <div
                                class="truncate font-mono text-[10px] text-zinc-500 tabular-nums dark:text-zinc-400"
                            >
                                {{ device.subtitle }}
                            </div>
                        </div>
                    </div>

                    <span
                        v-if="device.batteryStatus"
                        class="shrink-0 rounded border px-1.5 py-0.5 font-mono text-[10px] font-medium uppercase"
                        :class="device.batteryStatusClass"
                    >
                        {{ device.batteryStatus }}
                    </span>
                </div>

                <div
                    v-if="
                        device.batteryText ||
                        device.voltageText ||
                        device.crankText ||
                        device.wheelText ||
                        device.dropoutText
                    "
                    class="mt-2.5 flex flex-wrap items-center gap-x-3 gap-y-1 font-mono text-[11px] text-zinc-600 tabular-nums dark:text-zinc-300"
                >
                    <span
                        v-if="device.batteryText"
                        class="inline-flex items-center gap-1"
                    >
                        <Battery class="size-3 text-emerald-500" />
                        <span>{{ device.batteryText }}</span>
                        <span
                            v-if="device.batteryDrainText"
                            class="text-zinc-400 dark:text-zinc-500"
                        >
                            {{ device.batteryDrainText }}
                        </span>
                    </span>

                    <span
                        v-if="device.voltageText"
                        class="text-zinc-500 dark:text-zinc-400"
                    >
                        {{ device.voltageText }}
                    </span>

                    <span
                        v-if="device.crankText"
                        class="text-zinc-500 dark:text-zinc-400"
                    >
                        {{ device.crankText }}
                    </span>

                    <span
                        v-if="device.wheelText"
                        class="text-zinc-500 dark:text-zinc-400"
                    >
                        {{ device.wheelText }}
                    </span>

                    <span
                        v-if="device.dropoutText"
                        :class="device.dropoutClass"
                    >
                        {{ device.dropoutText }}
                    </span>
                </div>
            </div>
        </div>

        <!-- Compact Muted Footnote for Internal Subsystems -->
        <p
            v-if="collapsedSubsystemsLabel"
            class="font-mono text-[10px] text-zinc-400 dark:text-zinc-500"
        >
            Internal sensors: {{ collapsedSubsystemsLabel }}
        </p>
    </div>
</template>
