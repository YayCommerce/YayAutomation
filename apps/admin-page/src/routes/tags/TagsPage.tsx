import { useEffect, useState } from 'react';
import { Pencil, Search, Trash2 } from 'lucide-react';
import { Link } from 'react-router';
import { __, _n, sprintf } from '@wordpress/i18n';

import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button, LoadingButton } from '@/components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group';
import { Skeleton } from '@/components/ui/skeleton';
import { toast } from '@/components/ui/sonner';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageCard, PageTitle } from '@/components/widget/PageWidget';
import type { TagRow } from './api/tags.api';
import { useDeleteTag, useRenameTag, useTagsQuery } from './api/tags.query';

const DEBOUNCE_MS = 250;

/** Every tag with its customer and order links and the workflows that use it; rename and delete. */
export default function TagsPage() {
  const [typed, setTyped] = useState('');
  const [term, setTerm] = useState('');
  const [page, setPage] = useState(1);
  useEffect(() => {
    const timer = setTimeout(() => {
      setTerm(typed.trim());
      setPage(1);
    }, DEBOUNCE_MS);
    return () => clearTimeout(timer);
  }, [typed]);
  const { data, error, isPending, refetch } = useTagsQuery(term, page);
  const [renaming, setRenaming] = useState<TagRow | null>(null);
  const [deleting, setDeleting] = useState<TagRow | null>(null);

  return (
    <PageCard>
      <div className="flex flex-col gap-4">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <PageTitle>{__('Tags', 'yaymatik-automation-for-woocommerce')}</PageTitle>
          <InputGroup className="w-full sm:w-64">
            <InputGroupInput
              aria-label={__('Search tags', 'yaymatik-automation-for-woocommerce')}
              placeholder={__('Search tags', 'yaymatik-automation-for-woocommerce')}
              value={typed}
              onChange={(event) => setTyped(event.target.value)}
            />
            <InputGroupAddon align="inline-end">
              <Search aria-hidden />
            </InputGroupAddon>
          </InputGroup>
        </div>
        {error ? (
          <div className="flex items-center gap-2 text-sm" role="alert">
            {error.message}
            <Button variant="outline" size="sm" onClick={() => void refetch()}>
              {__('Try again', 'yaymatik-automation-for-woocommerce')}
            </Button>
          </div>
        ) : isPending ? (
          <div className="flex flex-col gap-2">
            {[0, 1, 2].map((row) => (
              <Skeleton key={row} className="h-9 w-full" />
            ))}
          </div>
        ) : data.items.length === 0 ? (
          <p className="text-muted-foreground py-8 text-center text-sm">
            {term
              ? sprintf(
                  /* translators: %s: the search term */ __(
                    'No tags match “%s”.',
                    'yaymatik-automation-for-woocommerce',
                  ),
                  term,
                )
              : __(
                  'No tags yet. Workflows make them with Add customer tag and Add order tag, and you can add them in an order’s Tags box.',
                  'yaymatik-automation-for-woocommerce',
                )}
          </p>
        ) : (
          <>
            <div className="overflow-x-auto">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>{__('Name', 'yaymatik-automation-for-woocommerce')}</TableHead>
                    <TableHead className="text-right">
                      {__('Customers', 'yaymatik-automation-for-woocommerce')}
                    </TableHead>
                    <TableHead className="text-right">{__('Orders', 'yaymatik-automation-for-woocommerce')}</TableHead>
                    <TableHead>{__('Used in', 'yaymatik-automation-for-woocommerce')}</TableHead>
                    <TableHead className="sr-only">{__('Actions', 'yaymatik-automation-for-woocommerce')}</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {data.items.map((tag) => (
                    <TableRow key={tag.key}>
                      <TableCell className="font-medium">{tag.name}</TableCell>
                      <TableCell className="text-right tabular-nums">{tag.customers}</TableCell>
                      <TableCell className="text-right tabular-nums">{tag.orders}</TableCell>
                      <TableCell>
                        {tag.usedIn.length === 0 ? (
                          <span className="text-muted-foreground">—</span>
                        ) : (
                          <span className="flex flex-wrap gap-x-2">
                            {tag.usedIn.map((workflow) => (
                              <Link key={workflow.id} className="underline" to={`/workflows/${workflow.id}`}>
                                {workflow.name}
                              </Link>
                            ))}
                          </span>
                        )}
                      </TableCell>
                      <TableCell className="text-right whitespace-nowrap">
                        <Button
                          variant="ghost"
                          size="sm"
                          aria-label={sprintf(
                            /* translators: %s: a tag's name */ __('Rename %s', 'yaymatik-automation-for-woocommerce'),
                            tag.name,
                          )}
                          onClick={() => setRenaming(tag)}
                        >
                          <Pencil aria-hidden />
                          {__('Rename', 'yaymatik-automation-for-woocommerce')}
                        </Button>
                        <Button
                          variant="ghost"
                          size="sm"
                          aria-label={sprintf(
                            /* translators: %s: a tag's name */ __('Delete %s', 'yaymatik-automation-for-woocommerce'),
                            tag.name,
                          )}
                          onClick={() => setDeleting(tag)}
                        >
                          <Trash2 aria-hidden />
                          {__('Delete', 'yaymatik-automation-for-woocommerce')}
                        </Button>
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
            {(page > 1 || data.hasMore) && (
              <div className="flex items-center justify-end gap-2">
                <Button variant="outline" size="sm" disabled={page === 1} onClick={() => setPage(page - 1)}>
                  {__('Previous', 'yaymatik-automation-for-woocommerce')}
                </Button>
                <Button variant="outline" size="sm" disabled={!data.hasMore} onClick={() => setPage(page + 1)}>
                  {__('Next', 'yaymatik-automation-for-woocommerce')}
                </Button>
              </div>
            )}
          </>
        )}
      </div>
      {renaming && <RenameDialog tag={renaming} onClose={() => setRenaming(null)} />}
      {deleting && <DeleteDialog tag={deleting} onClose={() => setDeleting(null)} />}
    </PageCard>
  );
}

function RenameDialog({ tag, onClose }: { tag: TagRow; onClose: () => void }) {
  const [name, setName] = useState(tag.name);
  const rename = useRenameTag();
  const save = () =>
    rename.mutate(
      { key: tag.key, name },
      {
        onSuccess: () => {
          toast.success(__('Tag renamed.', 'yaymatik-automation-for-woocommerce'));
          onClose();
        },
      },
    );
  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent>
        <form
          className="flex flex-col gap-4"
          onSubmit={(event) => {
            event.preventDefault();
            save();
          }}
        >
          <DialogHeader>
            <DialogTitle>{__('Rename tag', 'yaymatik-automation-for-woocommerce')}</DialogTitle>
            <DialogDescription>
              {__('Workflows that use this tag keep it under its new name.', 'yaymatik-automation-for-woocommerce')}
            </DialogDescription>
          </DialogHeader>
          <Field data-invalid={rename.isError}>
            <FieldLabel htmlFor="tag-name">{__('Name', 'yaymatik-automation-for-woocommerce')}</FieldLabel>
            <Input
              id="tag-name"
              value={name}
              maxLength={100}
              aria-invalid={rename.isError}
              onChange={(event) => setName(event.target.value)}
            />
            {rename.isError && <FieldError>{rename.error.message}</FieldError>}
          </Field>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={onClose}>
              {__('Cancel', 'yaymatik-automation-for-woocommerce')}
            </Button>
            <LoadingButton type="submit" loading={rename.isPending} disabled={name.trim() === ''}>
              {__('Save', 'yaymatik-automation-for-woocommerce')}
            </LoadingButton>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}

function DeleteDialog({ tag, onClose }: { tag: TagRow; onClose: () => void }) {
  const remove = useDeleteTag();
  const links = tag.customers + tag.orders;
  return (
    <AlertDialog open onOpenChange={(open) => !open && onClose()}>
      <AlertDialogContent>
        <AlertDialogHeader>
          <AlertDialogTitle>
            {sprintf(
              /* translators: %s: a tag's name */ __('Delete “%s”?', 'yaymatik-automation-for-woocommerce'),
              tag.name,
            )}
          </AlertDialogTitle>
          <AlertDialogDescription asChild>
            <div className="flex flex-col gap-2">
              <p>
                {sprintf(
                  /* translators: %d: number of customers and orders that have the tag */ _n(
                    'It comes off %d customer or order.',
                    'It comes off %d customers and orders.',
                    links,
                    'yaymatik-automation-for-woocommerce',
                  ),
                  links,
                )}
              </p>
              {tag.usedIn.length === 0 ? (
                <p>{__('No workflow uses it.', 'yaymatik-automation-for-woocommerce')}</p>
              ) : (
                <>
                  <p>
                    {__(
                      'These workflows use it. They keep it, and the tag comes back when one of them adds it:',
                      'yaymatik-automation-for-woocommerce',
                    )}
                  </p>
                  <ul className="list-disc ps-5">
                    {tag.usedIn.map((workflow) => (
                      <li key={workflow.id}>{workflow.name}</li>
                    ))}
                  </ul>
                </>
              )}
              {remove.isError && (
                <p className="text-destructive" role="alert">
                  {remove.error.message}
                </p>
              )}
            </div>
          </AlertDialogDescription>
        </AlertDialogHeader>
        <AlertDialogFooter>
          <AlertDialogCancel>{__('Cancel', 'yaymatik-automation-for-woocommerce')}</AlertDialogCancel>
          <LoadingButton
            variant="destructive"
            loading={remove.isPending}
            onClick={() =>
              remove.mutate(tag.key, {
                onSuccess: () => {
                  toast.success(__('Tag deleted.', 'yaymatik-automation-for-woocommerce'));
                  onClose();
                },
              })
            }
          >
            {__('Delete', 'yaymatik-automation-for-woocommerce')}
          </LoadingButton>
        </AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  );
}
