export type LogLevel = 'emergency' | 'alert' | 'critical' | 'error' | 'warning' | 'notice' | 'info' | 'debug';
export type LogLevelFilter = 'all' | 'errors' | 'warnings' | 'info';

export type LogSource = { key: string; name: string; path: string; laravel: boolean; readable: boolean; bytes: number; modified: string };

export type LogEntry = {
    id: string;
    time: string | null;
    level: LogLevel;
    channel: string | null;
    message: string;
    reason?: string | null;
    context: string | null;
    trace: string | null;
    refs: Record<string, string>;
};

export type LogGroup = { message: string; level: 'error' | 'warning'; count: number; last: string | null };

export type LogPage = {
    sources: LogSource[];
    source: LogSource | null;
    entries: LogEntry[];
    summary: { errors: number; warnings: number; last_error: string | null; top: LogGroup[] };
    pagination: { page: number; pages: number; total: number };
    scanned_bytes: number;
    truncated: boolean;
    filters: { source: string | null; level: LogLevelFilter; q: string; page: number };
};
