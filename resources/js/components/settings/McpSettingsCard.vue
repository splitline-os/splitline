<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    Bot,
    Check,
    Copy,
    Info,
    KeyRound,
    Lock,
    RefreshCw,
    ShieldCheck,
    Terminal,
    Trash2,
} from '@lucide/vue';
import { computed, onUnmounted, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import {
    revokeMcpToken,
    rotateMcpToken,
    updateMcp,
} from '@/actions/App/Http/Controllers/SettingsController';
import { formatRelativeTime } from '@/lib/format';

export interface McpSettingsPayload {
    enabled: boolean;
    web_ceiling_open: boolean;
    web_enabled: boolean;
    locked_reason: string | null;
    endpoint_url: string;
    artisan_path?: string;
    stdio_command: string;
    docker_stdio_command: string;
    token_managed_by_env: boolean;
    token_is_weak: boolean;
    has_token: boolean;
    token_preview: string | null;
    token_created_at: string | null;
    rate_limit_per_minute: number;
}

type SnippetTab = 'claude-cursor' | 'opencode' | 'vscode' | 'docker' | 'local';

const props = defineProps<{
    mcp: McpSettingsPayload;
}>();

const page = usePage();

function readFlashedToken(): string | null {
    const token = page.flash?.mcp_new_token;

    return typeof token === 'string' && token.length > 0 ? token : null;
}

const isUpdatingWeb = ref(false);
const isRotatingToken = ref(false);
const isRevokingToken = ref(false);
const confirmingAction = ref<'rotate' | 'revoke' | null>(null);
const activeTab = ref<SnippetTab>('claude-cursor');
const copiedKey = ref<string | null>(null);
const revealedToken = ref<string | null>(readFlashedToken());

let copiedTimer: ReturnType<typeof setTimeout> | null = null;

watch(
    () => page.flash?.mcp_new_token,
    (nextToken) => {
        if (typeof nextToken === 'string' && nextToken.length > 0) {
            revealedToken.value = nextToken;
        }
    },
);

onUnmounted(() => {
    if (copiedTimer !== null) {
        clearTimeout(copiedTimer);
        copiedTimer = null;
    }
});

const statusBadge = computed<{
    label: string;
    classes: string;
    dotClass: string | null;
}>(() => {
    if (!props.mcp.enabled) {
        return {
            label: 'Disabled (Env)',
            classes:
                'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400',
            dotClass: null,
        };
    }

    if (props.mcp.web_enabled && props.mcp.has_token) {
        return {
            label: 'HTTP Active',
            classes: 'bg-emerald-500/12 text-emerald-700 dark:text-emerald-400',
            dotClass: 'bg-emerald-500',
        };
    }

    if (props.mcp.web_enabled && !props.mcp.has_token) {
        return {
            label: 'HTTP Needs Token',
            classes: 'bg-amber-500/15 text-amber-700 dark:text-amber-400',
            dotClass: 'bg-amber-500',
        };
    }

    return {
        label: 'Stdio Only',
        classes:
            'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400',
        dotClass: null,
    };
});

const tokenCreatedLabel = computed<string | null>(() =>
    props.mcp.token_created_at
        ? formatRelativeTime(props.mcp.token_created_at)
        : null,
);

const SNIPPET_TABS: Array<{ key: SnippetTab; label: string }> = [
    { key: 'claude-cursor', label: 'Claude Code / Cursor' },
    { key: 'opencode', label: 'OpenCode' },
    { key: 'vscode', label: 'VS Code' },
    { key: 'docker', label: 'Docker Exec (Stdio)' },
    { key: 'local', label: 'Local Dev (Stdio)' },
];

const snippetTokenPlaceholder = computed<string>(
    () => revealedToken.value ?? '<TOKEN>',
);

function splitCommand(raw: string): { command: string; args: string[] } {
    const [command = '', ...args] = raw.trim().split(/\s+/);

    return { command, args };
}

const activeSnippet = computed<string>(() => {
    const headers = {
        Authorization: `Bearer ${snippetTokenPlaceholder.value}`,
    };

    if (activeTab.value === 'claude-cursor') {
        return JSON.stringify(
            {
                mcpServers: {
                    splitline: {
                        type: 'http',
                        url: props.mcp.endpoint_url,
                        headers,
                    },
                },
            },
            null,
            2,
        );
    }

    if (activeTab.value === 'opencode') {
        return JSON.stringify(
            {
                mcp: {
                    splitline: {
                        type: 'remote',
                        url: props.mcp.endpoint_url,
                        headers,
                        oauth: false,
                    },
                },
            },
            null,
            2,
        );
    }

    if (activeTab.value === 'vscode') {
        return JSON.stringify(
            {
                servers: {
                    splitline: {
                        type: 'http',
                        url: props.mcp.endpoint_url,
                        headers,
                    },
                },
            },
            null,
            2,
        );
    }

    if (activeTab.value === 'docker') {
        const { command, args } = splitCommand(props.mcp.docker_stdio_command);

        return JSON.stringify(
            {
                mcpServers: {
                    splitline: {
                        command,
                        args,
                    },
                },
            },
            null,
            2,
        );
    }

    const { command, args } = splitCommand(props.mcp.stdio_command);
    const artisanPath =
        props.mcp.artisan_path?.trim() || '/path/to/splitline/artisan';
    const resolvedArgs = args.map((arg) =>
        arg === 'artisan' ? artisanPath : arg,
    );

    return JSON.stringify(
        {
            mcpServers: {
                splitline: {
                    command,
                    args: resolvedArgs,
                },
            },
        },
        null,
        2,
    );
});

async function copyText(
    key: string,
    value: string,
    label: string,
): Promise<void> {
    let copied = false;

    if (navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(value);
            copied = true;
        } catch {
            copied = false;
        }
    }

    if (!copied) {
        let textarea: HTMLTextAreaElement | null = null;

        try {
            textarea = document.createElement('textarea');
            textarea.value = value;
            textarea.setAttribute('readonly', '');
            textarea.style.position = 'fixed';
            textarea.style.top = '-9999px';
            textarea.style.left = '-9999px';
            textarea.style.opacity = '0';
            document.body.appendChild(textarea);
            textarea.focus();
            textarea.select();
            copied = document.execCommand('copy');
        } catch {
            copied = false;
        } finally {
            if (textarea?.parentNode) {
                textarea.parentNode.removeChild(textarea);
            }
        }
    }

    if (!copied) {
        toast.error(
            'Clipboard unavailable over plain HTTP — select and copy manually.',
        );

        return;
    }

    copiedKey.value = key;

    if (copiedTimer !== null) {
        clearTimeout(copiedTimer);
    }

    copiedTimer = setTimeout(() => {
        if (copiedKey.value === key) {
            copiedKey.value = null;
        }
    }, 2000);

    toast.success(`${label} copied to clipboard.`);
}

function toggleWebEndpoint(): void {
    if (!props.mcp.web_ceiling_open || isUpdatingWeb.value) {
        return;
    }

    const nextEnabled = !props.mcp.web_enabled;

    router.patch(
        updateMcp.url(),
        { web_enabled: nextEnabled },
        {
            preserveScroll: true,
            onStart: () => {
                isUpdatingWeb.value = true;
            },
            onSuccess: () => {
                const status = page.props.flash?.status;
                toast.success(
                    typeof status === 'string' && status.length > 0
                        ? status
                        : nextEnabled
                          ? 'MCP HTTP endpoint enabled.'
                          : 'MCP HTTP endpoint disabled.',
                );
            },
            onError: (errors) => {
                toast.error(
                    errors.web_enabled || 'Unable to update MCP HTTP endpoint.',
                );
            },
            onFinish: () => {
                isUpdatingWeb.value = false;
            },
        },
    );
}

function requestTokenRotation(): void {
    if (props.mcp.token_managed_by_env || isRotatingToken.value) {
        return;
    }

    if (props.mcp.has_token) {
        confirmingAction.value = 'rotate';

        return;
    }

    executeTokenRotation();
}

function executeTokenRotation(): void {
    if (props.mcp.token_managed_by_env || isRotatingToken.value) {
        return;
    }

    confirmingAction.value = null;

    router.post(
        rotateMcpToken.url(),
        {},
        {
            preserveScroll: true,
            onStart: () => {
                isRotatingToken.value = true;
            },
            onSuccess: () => {
                const status = page.props.flash?.status;
                toast.success(
                    typeof status === 'string' && status.length > 0
                        ? status
                        : 'MCP bearer token updated.',
                );
            },
            onError: (errors) => {
                toast.error(
                    errors.mcp_token || 'Unable to generate MCP bearer token.',
                );
            },
            onFinish: () => {
                isRotatingToken.value = false;
            },
        },
    );
}

function executeTokenRevocation(): void {
    if (
        props.mcp.token_managed_by_env ||
        !props.mcp.has_token ||
        isRevokingToken.value
    ) {
        return;
    }

    confirmingAction.value = null;

    router.delete(revokeMcpToken.url(), {
        preserveScroll: true,
        onStart: () => {
            isRevokingToken.value = true;
        },
        onSuccess: () => {
            revealedToken.value = null;
            const status = page.props.flash?.status;
            toast.success(
                typeof status === 'string' && status.length > 0
                    ? status
                    : 'MCP bearer token revoked.',
            );
        },
        onError: (errors) => {
            toast.error(
                errors.mcp_token || 'Unable to revoke MCP bearer token.',
            );
        },
        onFinish: () => {
            isRevokingToken.value = false;
        },
    });
}
</script>

<template>
    <section
        class="rounded-xl border border-zinc-200/90 bg-white p-6 dark:border-zinc-800/90 dark:bg-[#141417]"
    >
        <!-- Header -->
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div class="space-y-1">
                <div class="flex items-center gap-2">
                    <Bot
                        class="size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                    />
                    <h2
                        class="text-base font-semibold tracking-tight text-zinc-900 dark:text-zinc-100"
                    >
                        MCP Server (AI Clients)
                    </h2>
                </div>
                <p class="text-sm text-zinc-500 dark:text-zinc-400">
                    Connect external AI assistants to your local Splitline
                    endurance and health telemetry over Streamable HTTP or
                    stdio.
                </p>
            </div>

            <div class="flex shrink-0 flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center gap-1 rounded-full bg-sky-500/12 px-2.5 py-0.5 font-mono text-[10px] font-medium text-sky-700 dark:text-sky-300"
                >
                    <ShieldCheck class="size-3" />
                    Read-Only
                </span>

                <span
                    class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 font-mono text-[10px] font-medium"
                    :class="statusBadge.classes"
                >
                    <span
                        v-if="statusBadge.dotClass"
                        class="size-1.5 rounded-full"
                        :class="statusBadge.dotClass"
                    />
                    {{ statusBadge.label }}
                </span>
            </div>
        </div>

        <!-- Endpoints Overview -->
        <div class="mt-5 grid gap-3 sm:grid-cols-2">
            <div
                class="rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/60 p-4 dark:border-zinc-800 dark:bg-zinc-900/40"
            >
                <div class="flex items-center justify-between gap-2">
                    <span
                        class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        Streamable HTTP Endpoint
                    </span>
                    <button
                        type="button"
                        class="inline-flex cursor-pointer items-center gap-1 rounded-md border border-zinc-200 bg-white px-2 py-0.5 font-mono text-[10px] font-medium text-zinc-700 transition-colors hover:bg-zinc-50 dark:border-zinc-700 dark:bg-[#141417] dark:text-zinc-300 dark:hover:bg-zinc-800"
                        @click="
                            copyText(
                                'endpoint',
                                mcp.endpoint_url,
                                'Endpoint URL',
                            )
                        "
                    >
                        <Check
                            v-if="copiedKey === 'endpoint'"
                            class="size-3 text-emerald-600 dark:text-emerald-400"
                        />
                        <Copy v-else class="size-3" />
                        {{ copiedKey === 'endpoint' ? 'Copied' : 'Copy' }}
                    </button>
                </div>
                <p
                    class="mt-2 font-mono text-xs font-medium break-all text-zinc-900 dark:text-zinc-100"
                >
                    {{ mcp.endpoint_url }}
                </p>
                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                    Bearer-authenticated · rate limited to
                    {{ mcp.rate_limit_per_minute }} req/min.
                </p>
            </div>

            <div
                class="rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/60 p-4 dark:border-zinc-800 dark:bg-zinc-900/40"
            >
                <div class="flex items-center justify-between gap-2">
                    <span
                        class="flex items-center gap-1.5 font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                    >
                        <Terminal class="size-3" />
                        Stdio Command (Docker)
                    </span>
                    <button
                        type="button"
                        class="inline-flex cursor-pointer items-center gap-1 rounded-md border border-zinc-200 bg-white px-2 py-0.5 font-mono text-[10px] font-medium text-zinc-700 transition-colors hover:bg-zinc-50 dark:border-zinc-700 dark:bg-[#141417] dark:text-zinc-300 dark:hover:bg-zinc-800"
                        @click="
                            copyText(
                                'docker-stdio',
                                mcp.docker_stdio_command,
                                'Docker stdio command',
                            )
                        "
                    >
                        <Check
                            v-if="copiedKey === 'docker-stdio'"
                            class="size-3 text-emerald-600 dark:text-emerald-400"
                        />
                        <Copy v-else class="size-3" />
                        {{ copiedKey === 'docker-stdio' ? 'Copied' : 'Copy' }}
                    </button>
                </div>
                <p
                    class="mt-2 font-mono text-xs font-medium break-all text-zinc-900 dark:text-zinc-100"
                >
                    {{ mcp.docker_stdio_command }}
                </p>
                <div
                    class="mt-2 flex flex-wrap items-center justify-between gap-2 border-t border-zinc-200/70 pt-2 dark:border-zinc-800/70"
                >
                    <p
                        class="min-w-0 font-mono text-[11px] break-all text-zinc-500 dark:text-zinc-400"
                    >
                        <span
                            class="font-sans text-zinc-400 dark:text-zinc-500"
                        >
                            Local dev:
                        </span>
                        {{ mcp.stdio_command }}
                    </p>
                    <button
                        type="button"
                        class="inline-flex shrink-0 cursor-pointer items-center gap-1 rounded border border-zinc-200 bg-white px-1.5 py-0.5 font-mono text-[10px] font-medium text-zinc-600 transition-colors hover:bg-zinc-50 dark:border-zinc-700 dark:bg-[#141417] dark:text-zinc-300 dark:hover:bg-zinc-800"
                        @click="
                            copyText(
                                'local-stdio',
                                mcp.stdio_command,
                                'Local stdio command',
                            )
                        "
                    >
                        <Check
                            v-if="copiedKey === 'local-stdio'"
                            class="size-2.5 text-emerald-600 dark:text-emerald-400"
                        />
                        <Copy v-else class="size-2.5" />
                        {{ copiedKey === 'local-stdio' ? 'Copied' : 'Copy' }}
                    </button>
                </div>
            </div>
        </div>

        <!-- HTTP Endpoint Toggle -->
        <div
            class="mt-4 rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/60 p-4 dark:border-zinc-800 dark:bg-zinc-900/40"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="min-w-0 space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3
                            class="text-sm font-semibold text-zinc-900 dark:text-zinc-100"
                        >
                            HTTP Endpoint
                        </h3>
                        <span
                            v-if="!mcp.web_ceiling_open && mcp.locked_reason"
                            class="inline-flex items-center gap-1 rounded-full bg-zinc-200/80 px-2 py-0.5 font-mono text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            <Lock class="size-2.5" />
                            Locked OFF ({{ mcp.locked_reason }})
                        </span>
                    </div>
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">
                        <template v-if="!mcp.web_ceiling_open">
                            Disabled by server environment configuration. Remove
                            <code
                                class="rounded bg-zinc-200/70 px-1 py-0.5 font-mono text-[11px] text-zinc-800 dark:bg-zinc-800 dark:text-zinc-200"
                                >{{ mcp.locked_reason }}</code
                            >
                            (or set it to
                            <span class="font-mono">true</span>) to allow
                            enabling here.
                        </template>
                        <template v-else>
                            Expose the read-only Streamable HTTP server at
                            <code class="font-mono text-[11px]">/mcp</code>.
                            Disabling returns HTTP 404 immediately.
                        </template>
                    </p>
                </div>

                <button
                    type="button"
                    role="switch"
                    :aria-checked="mcp.web_enabled"
                    :disabled="!mcp.web_ceiling_open || isUpdatingWeb"
                    class="relative inline-flex h-6 w-11 shrink-0 cursor-pointer items-center rounded-full border-2 border-transparent transition-colors focus-visible:ring-2 focus-visible:ring-emerald-500/40 focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                    :class="
                        mcp.web_enabled
                            ? 'bg-emerald-600 dark:bg-emerald-500'
                            : 'bg-zinc-300 dark:bg-zinc-700'
                    "
                    @click="toggleWebEndpoint"
                >
                    <span class="sr-only">Toggle MCP HTTP endpoint</span>
                    <span
                        class="pointer-events-none inline-block size-5 transform rounded-full bg-white shadow-xs transition-transform"
                        :class="
                            mcp.web_enabled ? 'translate-x-5' : 'translate-x-0'
                        "
                    />
                </button>
            </div>
        </div>

        <!-- Bearer Token Management -->
        <div
            class="mt-4 rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/60 p-4 dark:border-zinc-800 dark:bg-zinc-900/40"
        >
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <KeyRound
                            class="size-3.5 text-zinc-500 dark:text-zinc-400"
                        />
                        <h3
                            class="text-sm font-semibold text-zinc-900 dark:text-zinc-100"
                        >
                            Bearer Token
                        </h3>
                        <span
                            v-if="mcp.token_managed_by_env"
                            class="inline-flex items-center gap-1 rounded-full bg-zinc-200/80 px-2 py-0.5 font-mono text-[10px] font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                        >
                            <Lock class="size-2.5" />
                            Managed by MCP_TOKEN
                        </span>
                    </div>

                    <div
                        v-if="mcp.has_token"
                        class="flex flex-wrap items-center gap-2 text-xs text-zinc-600 dark:text-zinc-400"
                    >
                        <code
                            class="rounded bg-white px-2 py-0.5 font-mono text-xs font-medium text-zinc-900 ring-1 ring-zinc-200/90 dark:bg-[#141417] dark:text-zinc-100 dark:ring-zinc-800"
                        >
                            {{ mcp.token_preview }}
                        </code>
                        <span
                            v-if="tokenCreatedLabel"
                            class="font-mono text-[11px] text-zinc-400 dark:text-zinc-500"
                        >
                            Created {{ tokenCreatedLabel }}
                        </span>
                        <span
                            v-else-if="mcp.token_managed_by_env"
                            class="text-xs text-zinc-500 dark:text-zinc-400"
                        >
                            Set in server environment — update
                            <code class="font-mono text-[11px]">MCP_TOKEN</code>
                            to rotate.
                        </span>
                    </div>

                    <p
                        v-else
                        class="flex items-center gap-1.5 text-xs text-amber-700 dark:text-amber-400"
                    >
                        <AlertTriangle class="size-3.5 shrink-0" />
                        No token configured. The HTTP endpoint fails closed
                        (401) until you generate a token or set
                        <code class="font-mono text-[11px]">MCP_TOKEN</code>.
                    </p>

                    <p
                        v-if="mcp.token_is_weak"
                        class="flex items-start gap-1.5 pt-1 text-xs text-amber-700 dark:text-amber-400"
                    >
                        <AlertTriangle class="mt-0.5 size-3.5 shrink-0" />
                        <span>
                            Your
                            <code class="font-mono text-[11px]">MCP_TOKEN</code>
                            is shorter than 32 characters. Use a strong random
                            secret of at least 32 characters (for example,
                            <code class="font-mono text-[11px]"
                                >openssl rand -hex 24</code
                            >).
                        </span>
                    </p>
                </div>

                <div
                    v-if="!mcp.token_managed_by_env"
                    class="flex shrink-0 flex-wrap items-center gap-2"
                >
                    <button
                        type="button"
                        :disabled="isRotatingToken || isRevokingToken"
                        class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg bg-zinc-900 px-3.5 py-2 text-xs font-medium text-white transition-colors hover:bg-zinc-800 disabled:cursor-not-allowed disabled:opacity-55 dark:bg-zinc-100 dark:text-zinc-950 dark:hover:bg-white"
                        @click="requestTokenRotation"
                    >
                        <RefreshCw
                            :class="[
                                'size-3.5',
                                isRotatingToken && 'animate-spin',
                            ]"
                        />
                        {{
                            mcp.has_token
                                ? isRotatingToken
                                    ? 'Rotating...'
                                    : 'Rotate Token'
                                : isRotatingToken
                                  ? 'Generating...'
                                  : 'Generate Token'
                        }}
                    </button>

                    <button
                        v-if="mcp.has_token"
                        type="button"
                        :disabled="isRotatingToken || isRevokingToken"
                        class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-rose-500/30 bg-white px-3 py-2 text-xs font-medium text-rose-700 transition-colors hover:bg-rose-50 disabled:cursor-not-allowed disabled:opacity-55 dark:border-rose-500/25 dark:bg-[#141417] dark:text-rose-400 dark:hover:bg-rose-500/10"
                        @click="confirmingAction = 'revoke'"
                    >
                        <Trash2 class="size-3.5" />
                        Revoke
                    </button>
                </div>
            </div>

            <!-- Inline Confirmation for Rotate / Revoke -->
            <div
                v-if="confirmingAction !== null && !mcp.token_managed_by_env"
                class="mt-3.5 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-500/30 bg-amber-500/8 px-3.5 py-2.5 text-xs dark:border-amber-500/25 dark:bg-amber-500/10"
            >
                <p class="text-amber-800 dark:text-amber-200">
                    <template v-if="confirmingAction === 'rotate'">
                        Rotating immediately invalidates the existing token.
                        Connected HTTP clients will need the new token.
                    </template>
                    <template v-else>
                        Revoking removes the stored token and causes
                        <code class="font-mono">/mcp</code> to reject all HTTP
                        requests with 401.
                    </template>
                </p>
                <div class="flex shrink-0 items-center gap-2">
                    <button
                        type="button"
                        class="cursor-pointer rounded-lg border border-zinc-200 bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 transition-colors hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800"
                        @click="confirmingAction = null"
                    >
                        Cancel
                    </button>
                    <button
                        v-if="confirmingAction === 'rotate'"
                        type="button"
                        :disabled="isRotatingToken"
                        class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg bg-zinc-900 px-3.5 py-1.5 text-xs font-medium text-white transition-colors hover:bg-zinc-800 disabled:cursor-not-allowed disabled:opacity-55 dark:bg-zinc-100 dark:text-zinc-950 dark:hover:bg-white"
                        @click="executeTokenRotation"
                    >
                        Confirm Rotate
                    </button>
                    <button
                        v-else
                        type="button"
                        :disabled="isRevokingToken"
                        class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg bg-rose-600 px-3.5 py-1.5 text-xs font-medium text-white transition-colors hover:bg-rose-700 disabled:cursor-not-allowed disabled:opacity-55"
                        @click="executeTokenRevocation"
                    >
                        Confirm Revoke
                    </button>
                </div>
            </div>

            <!-- One-Time Token Reveal Banner -->
            <div
                v-if="revealedToken"
                class="mt-3.5 rounded-xl border border-emerald-500/30 bg-emerald-500/8 p-3.5 dark:border-emerald-500/25 dark:bg-emerald-500/10"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p
                        class="text-xs font-medium text-emerald-800 dark:text-emerald-300"
                    >
                        Copy your new bearer token now — only its SHA-256 hash
                        is stored and it will not be shown again.
                    </p>
                    <button
                        type="button"
                        class="cursor-pointer font-mono text-[11px] text-emerald-700 hover:underline dark:text-emerald-300"
                        @click="revealedToken = null"
                    >
                        Dismiss
                    </button>
                </div>

                <div class="mt-2.5 flex flex-wrap items-center gap-2">
                    <code
                        class="min-w-0 flex-1 rounded-lg border border-emerald-500/25 bg-white px-3 py-2 font-mono text-xs break-all text-zinc-900 select-all dark:bg-[#141417] dark:text-zinc-100"
                    >
                        {{ revealedToken }}
                    </code>
                    <button
                        type="button"
                        class="inline-flex shrink-0 cursor-pointer items-center gap-1.5 rounded-lg bg-zinc-900 px-3 py-2 text-xs font-medium text-white transition-colors hover:bg-zinc-800 dark:bg-zinc-100 dark:text-zinc-950 dark:hover:bg-white"
                        @click="
                            copyText('new-token', revealedToken, 'Bearer token')
                        "
                    >
                        <Check
                            v-if="copiedKey === 'new-token'"
                            class="size-3.5 text-emerald-400 dark:text-emerald-600"
                        />
                        <Copy v-else class="size-3.5" />
                        {{
                            copiedKey === 'new-token' ? 'Copied' : 'Copy Token'
                        }}
                    </button>
                </div>
            </div>
        </div>

        <!-- Client Setup Snippets -->
        <div class="mt-5 border-t border-zinc-100 pt-5 dark:border-zinc-800/80">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <span
                    class="font-mono text-[10px] tracking-wider text-zinc-500 uppercase dark:text-zinc-400"
                >
                    Client Setup Snippets
                </span>

                <div
                    class="inline-flex flex-wrap rounded-lg border border-zinc-200/90 bg-[#f7f7f5] p-1 dark:border-zinc-800 dark:bg-zinc-900/70"
                >
                    <button
                        v-for="tab in SNIPPET_TABS"
                        :key="tab.key"
                        type="button"
                        class="cursor-pointer rounded-md px-2.5 py-1 text-xs font-medium transition-colors"
                        :class="
                            activeTab === tab.key
                                ? 'bg-white text-zinc-950 shadow-xs dark:bg-zinc-800 dark:text-white'
                                : 'text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100'
                        "
                        @click="activeTab = tab.key"
                    >
                        {{ tab.label }}
                    </button>
                </div>
            </div>

            <div
                class="mt-3 overflow-hidden rounded-xl border border-zinc-200/80 bg-[#f7f7f5]/70 dark:border-zinc-800 dark:bg-zinc-900/50"
            >
                <div
                    class="flex items-center justify-between gap-2 border-b border-zinc-200/80 px-3.5 py-2 dark:border-zinc-800"
                >
                    <span
                        class="font-mono text-[11px] text-zinc-500 dark:text-zinc-400"
                    >
                        <template v-if="activeTab === 'claude-cursor'">
                            Claude Code (.mcp.json) &amp; Cursor
                            (.cursor/mcp.json)
                        </template>
                        <template v-else-if="activeTab === 'opencode'">
                            OpenCode (opencode.json)
                        </template>
                        <template v-else-if="activeTab === 'vscode'">
                            VS Code (.vscode/mcp.json)
                        </template>
                        <template v-else-if="activeTab === 'docker'">
                            Claude Desktop &amp; local CLI (Docker container)
                        </template>
                        <template v-else>
                            Local PHP / Laravel development (stdio)
                        </template>
                    </span>

                    <button
                        type="button"
                        class="inline-flex cursor-pointer items-center gap-1 rounded-md border border-zinc-200 bg-white px-2.5 py-1 font-mono text-[11px] font-medium text-zinc-700 transition-colors hover:bg-zinc-50 dark:border-zinc-700 dark:bg-[#141417] dark:text-zinc-200 dark:hover:bg-zinc-800"
                        @click="
                            copyText('snippet', activeSnippet, 'Client config')
                        "
                    >
                        <Check
                            v-if="copiedKey === 'snippet'"
                            class="size-3 text-emerald-600 dark:text-emerald-400"
                        />
                        <Copy v-else class="size-3" />
                        {{ copiedKey === 'snippet' ? 'Copied' : 'Copy JSON' }}
                    </button>
                </div>

                <pre
                    class="overflow-x-auto p-3.5 font-mono text-xs leading-relaxed text-zinc-800 dark:text-zinc-200"
                ><code>{{ activeSnippet }}</code></pre>
            </div>

            <div
                class="mt-3 space-y-1.5 text-xs text-zinc-500 dark:text-zinc-400"
            >
                <p
                    v-if="activeTab === 'docker'"
                    class="flex items-start gap-1.5"
                >
                    <Info class="mt-0.5 size-3.5 shrink-0 text-zinc-400" />
                    <span>
                        Claude Desktop does not support fixed
                        <code class="font-mono text-[11px]"
                            >Authorization: Bearer</code
                        >
                        headers for remote HTTP servers. Use the Docker stdio
                        command above, or bridge over HTTP via
                        <code class="font-mono text-[11px]">mcp-remote</code>
                        with
                        <code class="font-mono text-[11px]"
                            >--header "Authorization: Bearer
                            &lt;TOKEN&gt;"</code
                        >.
                    </span>
                </p>
                <p class="flex items-start gap-1.5">
                    <Info class="mt-0.5 size-3.5 shrink-0 text-zinc-400" />
                    <span>
                        ChatGPT web connectors require OAuth 2.1 over public
                        HTTPS and are out of scope for Splitline's self-hosted
                        Bearer-token server.
                    </span>
                </p>
            </div>
        </div>
    </section>
</template>
