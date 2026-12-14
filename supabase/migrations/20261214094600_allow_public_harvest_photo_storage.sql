create policy "Public can read harvest listing photos"
    on storage.objects
    for select
    to anon, authenticated
    using (
        bucket_id = 'harvest-listings'
        and name like 'harvest/%'
    );

create policy "Public can upload harvest listing photos"
    on storage.objects
    for insert
    to anon, authenticated
    with check (
        bucket_id = 'harvest-listings'
        and name like 'harvest/%'
    );

create policy "Public can upsert harvest listing photos"
    on storage.objects
    for update
    to anon, authenticated
    using (
        bucket_id = 'harvest-listings'
        and name like 'harvest/%'
    )
    with check (
        bucket_id = 'harvest-listings'
        and name like 'harvest/%'
    );
