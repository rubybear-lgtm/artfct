import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';
import { store } from '@/routes/welcome';

type Choice = 'me' | 'team';

const CHOICES: { value: Choice; title: string; detail: string }[] = [
    {
        value: 'me',
        title: 'Just me',
        detail: 'A Pro trial on your own workspace.',
    },
    {
        value: 'team',
        title: 'My team',
        detail: 'A Team trial for you and up to 10 people.',
    },
];

/**
 * The one signup question (RUB-498). Only the chosen trial starts.
 */
export default function Welcome({ trialDays }: { trialDays: number }) {
    const { data, setData, post, processing, errors } = useForm<{
        choice: Choice;
        team_name: string;
    }>({
        choice: 'me',
        team_name: '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        post(store.url());
    };

    return (
        <>
            <Head title="Welcome" />
            <Card>
                <CardHeader>
                    <CardTitle className="text-xl">
                        Who will use Artfct?
                    </CardTitle>
                    <CardDescription>
                        Your {trialDays}-day trial starts now. No card needed,
                        and you keep Free if you don&apos;t add one.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <form className="flex flex-col gap-4" onSubmit={submit}>
                        <fieldset className="flex flex-col gap-2">
                            <legend className="sr-only">
                                Who will use Artfct
                            </legend>
                            {CHOICES.map((choice) => (
                                <label
                                    key={choice.value}
                                    className="flex cursor-pointer items-start gap-3 rounded-md border border-border p-3 has-[:checked]:border-primary"
                                >
                                    <input
                                        type="radio"
                                        name="choice"
                                        value={choice.value}
                                        checked={data.choice === choice.value}
                                        onChange={() =>
                                            setData('choice', choice.value)
                                        }
                                        className="mt-1"
                                    />
                                    <span className="flex flex-col">
                                        <span className="font-medium">
                                            {choice.title}
                                        </span>
                                        <span className="text-sm text-muted-foreground">
                                            {choice.detail}
                                        </span>
                                    </span>
                                </label>
                            ))}
                        </fieldset>
                        {data.choice === 'team' && (
                            <div className="flex flex-col gap-1.5">
                                <Label htmlFor="team_name">Team name</Label>
                                <Input
                                    id="team_name"
                                    name="team_name"
                                    value={data.team_name}
                                    onChange={(e) =>
                                        setData('team_name', e.target.value)
                                    }
                                    autoFocus
                                />
                                {errors.team_name && (
                                    <div
                                        role="alert"
                                        className="text-sm text-destructive"
                                    >
                                        {errors.team_name}
                                    </div>
                                )}
                            </div>
                        )}
                        <Button type="submit" disabled={processing}>
                            Start my {trialDays}-day trial
                        </Button>
                    </form>
                </CardContent>
            </Card>
        </>
    );
}

Welcome.layout = (page: React.ReactNode) => <AuthLayout>{page}</AuthLayout>;
