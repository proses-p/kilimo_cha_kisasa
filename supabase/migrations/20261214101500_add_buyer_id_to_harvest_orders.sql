alter table public.harvest_orders
    add column if not exists buyer_id bigint null
    references public.users(id) on delete set null;

create index if not exists harvest_orders_buyer_status_idx
    on public.harvest_orders (buyer_id, status, created_at desc);
