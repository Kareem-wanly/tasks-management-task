import { useEffect, useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import tasksApi from '@/api/tasksApi';
import { queryKeys } from '@/api/queryKeys';
import FormDialog from '@/components/ui/FormDialog';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import useApiMutation from '@/hooks/useApiMutation';
import useProject from '@/hooks/queries/useProject';
import useProjectOptions from '@/hooks/queries/useProjectOptions';
import useUserOptions from '@/hooks/queries/useUserOptions';
import { useAuth } from '@/lib/auth/AuthContext';
import { applyServerErrors } from '@/lib/forms';
import { showActionToast } from '@/lib/toast/ToastContext';
import type { Task, UserOption } from '@/types/api';
import { assigneeChoices } from '../assignees';
import { emptyTaskForm, newTaskFormSchema, NO_PROJECT, taskFormSchema, taskFormValues, toTaskInput, type TaskFormValues } from '../schemas';
import TaskFormFields from './TaskFormFields';

interface TaskFormDialogProps {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** Creates the task in this project and hides the project picker. */
  projectId?: number | null;
  /** Edits this task. */
  task?: Task | null;
  /** Prefills a new task from this one (Duplicate). */
  template?: Task | null;
}

export default function TaskFormDialog({ open, onOpenChange, projectId = null, task = null, template = null }: TaskFormDialogProps) {
  const navigate = useNavigate();
  const { can } = useAuth();
  const canAssign = can('tasks.assign');
  const isEdit = task !== null;
  const source = task ?? template;
  const fixedProjectId = projectId ?? source?.project?.id ?? null;
  // An imported Bitrix task may have no project; it keeps none when edited
  const withoutProject = isEdit && !task.project;
  const [createAnother, setCreateAnother] = useState(false);

  const form = useForm<TaskFormValues>({
    resolver: zodResolver(isEdit ? taskFormSchema : newTaskFormSchema),
    defaultValues: emptyTaskForm,
  });

  useEffect(() => {
    if (!open) return;
    const values = source ? taskFormValues(source, task === null) : emptyTaskForm;
    form.reset({ ...values, project_id: fixedProjectId ? String(fixedProjectId) : values.project_id });
    // eslint-disable-next-line react-hooks/exhaustive-deps -- reset once per open; a background refetch of the task must not wipe what the user typed
  }, [open, form]);

  const selectedProjectId = useWatch({ control: form.control, name: 'project_id' });
  const noProject = withoutProject || selectedProjectId === NO_PROJECT;
  const project = useProject(open && !noProject ? selectedProjectId : null);
  const projectOptions = useProjectOptions({ enabled: open && fixedProjectId === null && !withoutProject });
  // Without a project anyone can be the assignee
  const userOptions = useUserOptions({ enabled: open && noProject && can('users.view') });

  const candidates = noProject
    ? [task?.assignee, ...(userOptions.data ?? [])]
    : [project.data?.owner, ...(project.data?.members ?? [])];
  const unique: UserOption[] = [];
  for (const member of candidates) {
    if (member && !unique.some((m) => m.id === member.id)) unique.push(member);
  }
  // Goes to Bitrix24 (a task without a project does too): only its users can be assigned
  const bitrixOnly = isEdit ? task.needs_bitrix_assignee : noProject || project.data?.needs_bitrix_assignee === true;
  const members = assigneeChoices(unique, bitrixOnly, task?.assignee?.id ?? null);
  // Bitrix24 makes the creator responsible when none is chosen; an existing task can't lose its assignee
  const unassignedLabel = !bitrixOnly ? 'Unassigned' : isEdit ? null : 'Assign to me';

  const save = useApiMutation({
    mutationFn: (values: TaskFormValues) =>
      task
        ? tasksApi.update(task.id, toTaskInput(values, canAssign, true))
        : tasksApi.create(values.project_id === NO_PROJECT ? null : values.project_id, toTaskInput(values, canAssign, false)),
    // A new task gets an "Open" button instead of a plain toast
    successMessage: isEdit ? 'Task updated successfully.' : undefined,
    errorMessage: isEdit ? 'Failed to update task.' : 'Failed to create task.',
    invalidate: [queryKeys.tasks.all, queryKeys.projects.all],
    onSuccess: (saved) => {
      if (!isEdit) {
        showActionToast(`Task "${saved.title}" created.`, { label: 'Open', onClick: () => navigate(`/tasks/${saved.id}`) });
      }
      if (isEdit || !createAnother) {
        onOpenChange(false);
        return;
      }
      // Keep project, assignee, priority and date for the next task in a batch
      form.reset({ ...form.getValues(), title: '', description: '' });
      form.setFocus('title');
    },
    onError: (err) => applyServerErrors(err, form.setError),
  });

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      isDirty={form.formState.isDirty}
      title={isEdit ? 'Edit task' : template ? 'Duplicate task' : 'New task'}
      description={isEdit ? 'Update the task details.' : 'Add a task to a project.'}
      onSubmit={form.handleSubmit((values) => save.mutate(values))}
      submitLabel={isEdit ? 'Save changes' : 'Create task'}
      submitting={save.isPending}
      className="sm:max-w-lg"
    >
      <TaskFormFields
        control={form.control}
        showProjectSelect={fixedProjectId === null && !withoutProject}
        projects={projectOptions.data ?? []}
        loadingProjects={projectOptions.isPending && fixedProjectId === null}
        members={members}
        canAssign={canAssign}
        assigneeDisabled={!selectedProjectId && !withoutProject}
        projectDueDate={project.data?.due_date}
        task={task}
        unassignedLabel={unassignedLabel}
        disabled={save.isPending}
      />

      {!isEdit && (
        <div className="flex items-center gap-2">
          <Checkbox
            id="create-another"
            checked={createAnother}
            onCheckedChange={(checked) => setCreateAnother(checked === true)}
          />
          <Label htmlFor="create-another" className="text-sm font-normal text-muted-foreground">
            Create another after this one
          </Label>
        </div>
      )}
    </FormDialog>
  );
}
