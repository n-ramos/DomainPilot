export type NotificationRow = {
    id: number;
    kind:
        | 'alert'
        | 'warning'
        | 'resolved'
        | 'visual'
        | 'action'
        | 'failed'
        | 'done'
        | 'sync'
        | 'test';
    title: string;
    body: string;
    read: boolean;
    at: string;
};
